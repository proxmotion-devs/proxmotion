<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Backups\GoogleDriveExport;
use App\Domain\Google\GoogleApi;
use App\Domain\Google\GoogleDrive;
use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\Connections;
use App\Domain\Webhooks\WebhookDns;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\BackupExport;
use App\Models\BackupTarget;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeGoogle;
use Tests\TestCase;
use Throwable;

/** Copies in Google Drive (docs/adr/0083). */
final class GoogleDriveTest extends TestCase
{
    use RefreshDatabase;

    private const array CLIENT = ['client_id' => '123-abc.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-secret'];

    private const array ACCOUNT = self::CLIENT + ['refresh_token' => 'refresh-secret', 'account_id' => 'account-1', 'account_email' => 'backups@example.com'];

    private FakeGoogle $google;

    protected function setUp(): void
    {
        parent::setUp();
        $this->google = new FakeGoogle;
        $this->mock(WebhookDns::class)->shouldReceive('addresses')->andReturn(['192.0.2.1']);
    }

    private function owner(): static
    {
        return $this->actingAs(User::factory()->withTwoFactor()->create())->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_an_owner_signs_in_with_a_code_and_secrets_stay_on_the_server(): void
    {
        $page = route('admin.settings.connections.edit', 'google');
        $this->owner()->post(route('admin.settings.google.start'))->assertRedirect();
        $this->assertSame([], $this->google->calls, 'Without a client there is nothing to ask.');

        $this->put(route('admin.settings.connections.update', 'google'), self::CLIENT)->assertSessionHasNoErrors();
        $this->post(route('admin.settings.google.start'))->assertRedirect();
        $body = $this->get($page)->assertInertia(fn (Assert $p) => $p->where('google.pending.code', 'GQVQ-JKEC')->where('google.account', null)->where('secrets', ['client_secret']))->getContent();
        $this->assertStringNotContainsString('device-secret', (string) $body);
        $this->assertStringNotContainsString('device-secret', (string) json_encode(Cache::get('google-sign-in')));

        $this->post(route('admin.settings.google.check'));
        $asked = count($this->google->calls);
        $this->post(route('admin.settings.google.check'));
        $this->assertCount($asked, $this->google->calls, 'Google is not asked more often than it allows.');
        $this->assertNull(GoogleDrive::connected());

        // A lost answer does not end the sign-in.
        $this->google->device = 'down';
        $this->travel(6)->seconds();
        $this->post(route('admin.settings.google.check'));
        $this->get($page)->assertInertia(fn (Assert $p) => $p->where('google.pending.code', 'GQVQ-JKEC'));

        $this->google->device = 'allowed';
        $this->travel(6)->seconds();
        $this->post(route('admin.settings.google.check'));
        $this->assertSame('refresh-secret', GoogleDrive::connected()['refresh_token'] ?? null);
        $body = $this->get($page)->assertInertia(fn (Assert $p) => $p->where('google.pending', null)->where('google.account', 'backups@example.com'))->getContent();
        $this->assertStringNotContainsString('refresh-secret', (string) $body);
        $this->assertSame(['account' => 'backups@example.com'], AuditLog::query()->where('action', 'settings.google_connected')->sole()->properties);

        // Saving the same client keeps the sign-in, another one ends it.
        $this->put(route('admin.settings.connections.update', 'google'), ['client_secret' => 'GOCSPX-renewed'] + self::CLIENT)->assertSessionHasNoErrors();
        $this->assertNotNull(GoogleDrive::connected());
        $this->put(route('admin.settings.connections.update', 'google'), ['client_id' => '9-z.apps.googleusercontent.com', 'client_secret' => ''])->assertSessionHasErrors('client_secret');
        $this->put(route('admin.settings.connections.update', 'google'), ['client_id' => '9-z.apps.googleusercontent.com'] + self::CLIENT)->assertSessionHasNoErrors();
        $this->assertNull(GoogleDrive::connected());
    }

    public function test_a_refused_or_unticked_access_is_not_saved_and_only_owners_sign_in(): void
    {
        Connections::save('google', self::CLIENT);

        foreach (['denied' => GoogleApi::SCOPE, 'allowed' => 'openid'] as $device => $scope) {
            [$this->google->device, $this->google->scope] = [$device, $scope];
            Cache::flush();
            $this->owner()->post(route('admin.settings.google.start'));
            $this->post(route('admin.settings.google.check'))->assertRedirect();
            $this->assertNull(GoogleDrive::connected());
        }

        $calls = count($this->google->calls);
        $staff = User::factory()->withTwoFactor()->withPermissions([Permission::SettingsManage])->create();
        $this->actingAs($staff)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route('admin.settings.google.start'))->assertForbidden();
        $this->post(route('admin.settings.google.check'))->assertForbidden();
        $this->assertCount($calls, $this->google->calls);
    }

    public function test_panel_backups_are_written_read_back_and_deleted(): void
    {
        $directory = sys_get_temp_dir().'/pmx-google-'.bin2hex(random_bytes(4));
        config(['proxmotion.panel_backups.directory' => $directory]);
        Connections::save('google', self::ACCOUNT);
        $store = app(PanelBackupStore::class);

        try {
            $this->assertNull($store->test('google'));
            $this->assertSame([], $this->google->names());

            // Bigger than one piece, with the first piece cut and an answer lost.
            $name = 'proxmotion-20261223T100000Z-'.Str::uuid().'.pmxbackup';
            $content = random_bytes(GoogleDrive::PIECE).'the end';
            File::ensureDirectoryExists($directory);
            File::put($directory.'/'.$name, $content);
            $this->google->nextPiece = 'half';
            $store->upload('google', $name);
            $this->assertSame([$name], $this->google->names());
            File::delete($directory.'/'.$name);
            $this->assertTrue(File::get($store->fetch('google', $name)) === $content);
            $store->delete('google', $name);
            $this->assertSame([], $this->google->names());

            $this->google->revoked = true;
            Cache::flush();
            $error = $store->test('google');
            $this->assertStringContainsString('sign in to Google again', (string) ($error['replace']['error'] ?? ''));
            $this->assertStringNotContainsString('refresh-secret', (string) json_encode($error));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_a_target_needs_the_sign_in_and_keeps_the_account(): void
    {
        $target = ['type' => 'google', 'name' => 'Drive', 'customers' => true, 'is_active' => true, 'retention_days' => null];
        $this->owner()->post(route('admin.backup-targets.store'), $target)->assertSessionHasErrors('type');
        Connections::save('google', self::ACCOUNT);
        $this->post(route('admin.backup-targets.store'), $target)->assertSessionHasNoErrors();
        $this->assertSame('refresh-secret', BackupTarget::query()->sole()->config['refresh_token']);
        $this->assertStringNotContainsString('refresh-secret', (string) $this->get(route('admin.backup-targets.index'))->getContent());

        // It can be disabled after the connection is gone.
        Connections::forget('google');
        $this->patch(route('admin.backup-targets.update', BackupTarget::query()->sole()), ['is_active' => false] + $target)->assertSessionHasNoErrors();
        $this->assertFalse(BackupTarget::query()->sole()->is_active);

        // A new sign-in to the same account counts for the target, another account does not.
        Connections::save('google', ['account_id' => 'account-2', 'refresh_token' => 'of-another'] + self::ACCOUNT);
        $this->google->revoked = false;
        $this->assertSame('account-1', GoogleDrive::with(BackupTarget::query()->sole()->config)->owner()['id']);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->body(), 'of-another'));
    }

    public function test_a_copy_survives_lost_answers_and_is_removed_by_its_id(): void
    {
        $target = BackupTarget::query()->forceCreate(['name' => 'Drive', 'type' => 'google', 'customers' => true, 'is_active' => true, 'config' => self::ACCOUNT]);
        $content = 'first piece|second piece';
        $export = $this->export($target, strlen($content));
        $write = static function (int $offset, string $bytes) use ($export): void {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            (new GoogleDriveExport($export))->write(1, $offset, $stream);
            fclose($stream);
        };
        $this->google->nextPiece = 'lost';
        $write(0, 'first piece|');
        $this->assertNotNull($export->remote_id);
        $this->assertStringNotContainsString('upload_id', (string) json_encode($export));
        $write(12, 'second piece');
        // The job died before it saved the last part: it is sent again.
        $write(12, 'second piece');

        $driver = new GoogleDriveExport($export);
        $driver->complete();
        $this->assertSame('second', $driver->open()->read(12, 6));
        $this->assertSame([$export->uuid.'.vma'], $this->google->names());
        $driver->remove();
        $this->assertSame([], $this->google->names());
        $driver->remove();
        $this->assertThrows(fn () => $driver->open(), Throwable::class);
    }

    public function test_an_unconfigured_drive_is_no_target(): void
    {
        $this->assertFalse(app(PanelBackupStore::class)->isConfigured('google'));
        Connections::save('google', self::CLIENT);
        $this->assertFalse(app(PanelBackupStore::class)->isConfigured('google'));
        $this->assertThrows(fn () => app(PanelBackupStore::class)->fetch('dropbox', 'x'), PanelBackupFailed::class);
    }

    private function export(BackupTarget $target, int $size): BackupExport
    {
        $export = new BackupExport;
        $export->forceFill(['server_id' => Server::factory()->create()->id, 'backup_target_id' => $target->id, 'status' => 'running', 'size_bytes' => $size, 'bytes_done' => 0, 'checkpoint' => []])->save();

        return $export;
    }
}
