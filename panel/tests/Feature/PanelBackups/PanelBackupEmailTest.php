<?php

declare(strict_types=1);

namespace Tests\Feature\PanelBackups;

use App\Domain\Dashboard\Attention;
use App\Domain\Errors\ErrorCode;
use App\Domain\PanelBackups\BackupEmail;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelBackups;
use App\Domain\Settings\Branding;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Jobs\PanelBackups\EmailPanelBackup;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\PanelBackup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class PanelBackupEmailTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private PanelBackups $backups;

    private BackupMailTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/pmx-backups-'.Str::random(8);
        config([
            'proxmotion.panel_backups.key' => BackupKeys::generate(),
            'proxmotion.panel_backups.directory' => $this->directory,
            'proxmotion.panel_backups.email' => 'vault@example.com',
            'mail.default' => 'smtp',
        ]);
        Storage::fake('local');
        $this->backups = app(PanelBackups::class);
        $this->transport = new BackupMailTransport;
        Mail::mailer()->setSymfonyTransport($this->transport);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_only_verified_manual_and_scheduled_archives_are_queued_once(): void
    {
        Queue::fake([EmailPanelBackup::class]);
        foreach (['pre_update', 'pre_restore'] as $kind) {
            $backup = $this->backups->create($kind);
            $this->assertTrue($this->backups->verify($backup));
            $this->assertFalse(app(BackupEmail::class)->queue($backup, again: true));
        }

        $backup = $this->backups->create();
        $this->assertFalse(app(BackupEmail::class)->queue($backup, again: true));
        file_put_contents((string) $backup->path(), 'plain content');
        $this->assertFalse($this->backups->verify($backup));
        PanelSettings::save(['panel_backup_email' => null]);
        $old = $this->backups->create();
        $this->assertTrue($this->backups->verify($old));
        PanelSettings::save(['panel_backup_email' => 'vault@example.com']);
        $this->assertTrue($this->backups->verify($old->refresh()));
        Queue::assertNothingPushed();

        foreach (['scheduled', 'manual'] as $kind) {
            $backup = $this->backups->create($kind);
            $this->assertTrue($this->backups->verify($backup));
            $this->assertTrue($this->backups->verify($backup->refresh()));
            $this->assertSame('queued', $backup->refresh()->email_status);
        }
        Queue::assertPushed(EmailPanelBackup::class, 2);
    }

    public function test_cli_sends_the_exact_encrypted_file_and_restore_instructions_without_keys(): void
    {
        $this->artisan('panel-backups:create')->assertSuccessful();
        $backup = PanelBackup::query()->sole();
        $this->assertSame('sent', $backup->email_status);
        $this->assertNotNull($backup->email_sent_at);
        $this->assertSame(['vault@example.com'], $this->transport->recipients);
        $this->assertSame([$backup->file], $this->transport->files);
        $this->assertSame($backup->sha256, $this->transport->digest);
        $text = $this->transport->text;
        foreach (['PROXMOTION_BACKUP_KEY', 'APP_KEY', 'panel-backups:restore', $backup->sha256, (string) $backup->size_bytes] as $part) {
            $this->assertStringContainsString((string) $part, $text);
        }
        foreach (['https://', config('app.key'), config('proxmotion.panel_backups.key')] as $part) {
            $this->assertStringNotContainsString((string) $part, $text);
        }

        PanelSettings::save(['docs_url' => 'https://docs.example.com/docs/']);
        $admin = User::factory()->withTwoFactor()->create();
        $route = route('admin.panel-backups.email', $backup);
        $this->actingAs(User::factory()->withPermissions([Permission::PanelBackupsView])->withTwoFactor()->create())->post($route)->assertForbidden();
        $this->actingAs($admin)->post($route)->assertRedirect(route('password.confirm'));
        $this->assertSame(1, $this->transport->sent);
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->post($route)->assertRedirect();
        $this->assertSame(2, $this->transport->sent);
        $this->assertStringContainsString('https://docs.example.com/docs/guides/panel-backups.md', $this->transport->text);
        $this->assertTrue(AuditLog::query()->where('action', 'panel.backup_email_requested')->exists());
        $this->get(route('admin.panel-backups.index'))->assertInertia(fn (Assert $page) => $page
            ->where('backups.data.0.email_status', 'sent')
            ->where('backups.data.0.can_email', true)
            ->where('status.email_enabled', true));
    }

    public function test_a_large_archive_gets_one_notice_and_can_be_sent_after_raising_the_limit(): void
    {
        PanelSettings::save(['panel_backup_email_max_mb' => 1]);
        Storage::disk('local')->put(Branding::DIRECTORY.'/image.png', random_bytes(1048576));
        $backup = $this->backups->create();
        $this->assertTrue($this->backups->verify($backup));
        $this->assertSame('too_large', $backup->refresh()->email_status);
        $this->assertSame([], $this->transport->files);
        $this->assertStringContainsString((string) $backup->size_bytes, $this->transport->text);
        $this->assertStringContainsString('exceeds', $this->transport->text);
        $this->assertFalse(app(BackupEmail::class)->queue($backup, again: true));
        $this->assertTrue($this->backups->verify($backup));
        $this->assertSame(1, $this->transport->sent);
        PanelSettings::save(['panel_backup_email_max_mb' => 2]);
        $this->assertTrue(app(BackupEmail::class)->queue($backup->refresh(), again: true));
        $this->assertSame('sent', $backup->refresh()->email_status);
        $this->assertSame([$backup->file], $this->transport->files);
    }

    public function test_the_maximum_attachment_streams_through_the_mime_encoder(): void
    {
        // A pre-verified row with a ciphertext of exactly 50 MiB (ADR 0068 §2).
        $backup = $this->backups->create();
        $file = (string) $backup->path();
        $source = $this->directory.'/source';
        $handle = fopen($source, 'wb');
        ftruncate($handle, 50 * 1048576 - 24 - 50 * 21);
        fclose($handle);
        unlink($file);
        $digest = BackupKeys::cipher()->encrypt($source, $file);
        $backup->forceFill(['size_bytes' => filesize($file), 'sha256' => $digest, 'verified_at' => now(), 'verify_ok' => true])->save();
        $this->assertSame(50 * 1048576, $backup->size_bytes);
        PanelSettings::save(['panel_backup_email_max_mb' => 50]);
        $this->transport->stream = true;
        memory_reset_peak_usage();
        $base = memory_get_usage(true);
        $this->assertTrue(app(BackupEmail::class)->queue($backup));
        $this->assertLessThan(32 * 1048576, memory_get_peak_usage(true) - $base);
        $this->assertSame('sent', $backup->refresh()->email_status);
        $this->assertGreaterThan(69_900_000, $this->transport->bytes);
    }

    public function test_a_delivery_the_queue_lost_can_be_sent_again(): void
    {
        Queue::fake([EmailPanelBackup::class]);
        $backup = $this->backups->create();
        $this->assertTrue($this->backups->verify($backup));
        $this->travel(90)->minutes();
        $this->assertFalse(app(BackupEmail::class)->queue($backup->refresh(), again: true));
        $this->travel(31)->minutes();

        $this->actingAs(User::factory()->withTwoFactor()->create())->get(route('admin.panel-backups.index'))->assertInertia(fn (Assert $page) => $page
            ->where('backups.data.0.email_status', 'failed')
            ->where('backups.data.0.email_error', 'The email was lost in the queue. Send it again.')
            ->where('backups.data.0.can_email', true));
        $this->assertTrue(app(BackupEmail::class)->queue($backup->refresh(), again: true));
        $this->assertFalse(app(BackupEmail::class)->queue($backup->refresh(), again: true));
        Queue::assertPushed(EmailPanelBackup::class, 2);
    }

    public function test_log_and_its_failover_never_receive_the_message(): void
    {
        foreach (['log', 'failover', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            Mail::shouldReceive('raw')->never();
            $backup = $this->backups->create();
            $this->assertTrue($this->backups->verify($backup));
            $this->assertSame('failed', $backup->refresh()->email_status);
            $this->assertSame(BackupEmail::MAILER, $backup->email_error);
            $this->assertSame('succeeded', $backup->status);
        }
    }

    public function test_the_worker_rechecks_recipient_key_and_file_before_sending(): void
    {
        Queue::fake([EmailPanelBackup::class]);
        foreach (['changed', 'plain', 'key', 'recipient'] as $case) {
            $backup = $this->backups->create();
            $this->assertTrue($this->backups->verify($backup));
            $job = Queue::pushed(EmailPanelBackup::class)->last();
            $this->assertStringNotContainsString('vault@example.com', serialize($job));
            $key = config('proxmotion.panel_backups.key');
            match ($case) {
                'changed' => file_put_contents((string) $backup->path(), 'extra', FILE_APPEND),
                'plain' => file_put_contents((string) $backup->path(), 'plain content'),
                'key' => config(['proxmotion.panel_backups.key' => null]),
                'recipient' => PanelSettings::save(['panel_backup_email' => 'other@example.com']),
            };
            $job->handle(app(BackupEmail::class));
            $this->assertSame('failed', $backup->refresh()->email_status);
            $this->assertSame(0, $this->transport->sent);
            config(['proxmotion.panel_backups.key' => $key]);
        }
    }

    public function test_smtp_errors_are_discarded_before_retry_and_recovery_closes_the_error(): void
    {
        Queue::fake([EmailPanelBackup::class]);
        $backup = $this->backups->create();
        $this->assertTrue($this->backups->verify($backup));
        $job = Queue::pushed(EmailPanelBackup::class)->sole();
        $this->assertTrue($job->retryUntil()->isFuture());
        $this->transport->fail = true;
        for ($attempt = 1; $attempt <= $job->maxExceptions; $attempt++) {
            try {
                $job->handle(app(BackupEmail::class));
                $this->fail('The transport failed.');
            } catch (RuntimeException $error) {
                $this->assertSame(BackupEmail::FAILED, $error->getMessage());
                $this->assertNull($error->getPrevious());
                $this->assertSame('queued', $backup->refresh()->email_status);
                $this->assertSame(0, ErrorGroup::query()->count());
            }
        }

        $job->failed($error);
        $this->assertSame('succeeded', $backup->refresh()->status);
        $this->assertTrue($backup->verify_ok);
        $this->assertSame(BackupEmail::FAILED, $backup->email_error);
        $group = ErrorGroup::query()->sole();
        $this->assertSame(ErrorCode::PanelBackupEmailFailed->value, $group->code);
        $this->assertNull($group->recovered_at);
        // The backup succeeded, so only this error can alert administrators.
        $this->assertSame('panel_backup_email', $group->source);
        $this->assertSame(1, collect(app(Attention::class)->items(User::factory()->create()))->firstWhere('key', 'errors')['count'] ?? null);
        $this->assertStringNotContainsString('smtp-secret', $group->toJson());
        $this->assertStringNotContainsString('vault@example.com', $group->toJson());

        $this->transport->fail = false;
        $this->assertTrue(app(BackupEmail::class)->queue($backup, again: true));
        $job->handle(app(BackupEmail::class));
        $this->assertSame(0, $this->transport->sent);
        Queue::pushed(EmailPanelBackup::class)->last()->handle(app(BackupEmail::class));
        $this->assertSame('sent', $backup->refresh()->email_status);
        $this->assertNotNull($group->refresh()->recovered_at);
    }
}

final class BackupMailTransport extends AbstractTransport
{
    public int $sent = 0;

    public bool $fail = false;

    public bool $stream = false;

    public int $bytes = 0;

    public string $text = '';

    public ?string $digest = null;

    /** @var list<string> */
    public array $recipients = [];

    /** @var list<string|null> */
    public array $files = [];

    public function __toString(): string
    {
        return 'backup-test';
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->fail) {
            throw new RuntimeException('smtp-secret vault@example.com');
        }

        if ($this->stream) {
            foreach ($message->toIterable() as $chunk) {
                $this->bytes += strlen($chunk);
            }

            return;
        }

        /** @var Email $email */
        $email = $message->getOriginalMessage();
        $this->sent++;
        $this->text = (string) $email->getTextBody();
        $this->recipients = array_map(fn ($address) => $address->getAddress(), $email->getTo());
        foreach ($email->getAttachments() as $attachment) {
            $this->files[] = $attachment->getFilename();
            $this->digest = hash('sha256', $attachment->getBody());
        }
    }
}
