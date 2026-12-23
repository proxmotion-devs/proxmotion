<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Backups\Archive;
use App\Domain\Backups\BackupDownloads;
use App\Domain\Backups\BackupExports;
use App\Domain\Backups\BackupReader;
use App\Domain\Backups\ExportDriver;
use App\Domain\Backups\ExportDrivers;
use App\Domain\Backups\StorageConnection;
use App\Domain\Settings\PanelSettings;
use App\Enums\ApiScope;
use App\Enums\BackupKind;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Jobs\CopyBackup;
use App\Models\Backup;
use App\Models\BackupExport;
use App\Models\BackupTarget;
use App\Models\BillingSystem;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage as Disks;
use Illuminate\Support\Str;
use RuntimeException;

final class BackupTransferTest extends ApiTestCase
{
    private Server $server;

    private Backup $backup;

    private BackupTarget $target;

    private Storage $archiveStorage;

    private string $url;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $disk = Disks::fake('archives');
        $this->target = BackupTarget::query()->forceCreate(['name' => 'Remote', 'type' => 'sftp', 'customers' => true, 'is_active' => true, 'config' => ['password' => 'fixture-credential'], 'retention_days' => 1]);
        $this->package->forceFill(['backup_slots' => 1, 'backup_targets' => [$this->target->uuid]])->save();
        $this->archiveStorage = $this->node->storages()->forceCreate(['name' => 'archive', 'type' => 'nfs', 'content' => ['backup'], 'use_for_backups' => true, 'is_available' => true, 'reader' => 'mount', 'reader_config' => ['base' => rtrim($disk->path(''), '/')]]);
        $this->server = $this->provisionedServer();
        $this->url = "/api/v1/servers/{$this->server->uuid}/backups";
        $this->api('POST', $this->url)->assertAccepted();
        $this->backup = Backup::query()->sole();
        $this->backup->forceFill(['size_bytes' => 5])->save();
        $this->url .= '/'.$this->backup->uuid;
        $file = 'dump/'.BackupReader::file($this->backup);
        $disk->put($file, 'hello');
        $this->path = $disk->path($file);
        Queue::fake([CopyBackup::class]);
        // One part per job, so copies go on from their checkpoint.
        config(['proxmotion.backups.copy_seconds' => 0]);
    }

    private function link(): string
    {
        return $this->api('POST', $this->url.'/download')->assertCreated()->json('data.url');
    }

    public function test_download_is_consumed_before_streaming_and_pins_until_finished(): void
    {
        $url = $this->link();
        $this->get($url.'&changed=1')->assertForbidden();
        $this->get($url, ['Range' => 'bytes=1-'])->assertStatus(416);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Length', '5')->assertHeader('X-Accel-Buffering', 'no')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertTrue($this->backup->isPinned());
        $this->get($url)->assertForbidden();
        $this->api('DELETE', $this->url)->assertConflict()->assertJsonPath('error', 'backup_pinned');
        $this->api('POST', $this->url.'/restore')->assertConflict()->assertJsonPath('error', 'backup_pinned');
        $this->assertSame('hello', $response->streamedContent());
        $this->assertFalse($this->backup->isPinned());
        $this->get($url)->assertForbidden();
        foreach (['issued', 'redeemed', 'finished'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'backup.download_'.$action]);
        }
    }

    public function test_links_lead_to_the_download_address(): void
    {
        $path = '/'.$this->server->uuid.'/'.$this->backup->uuid.'?';
        $this->assertStringStartsWith(url('/').$path, $this->link());
        PanelSettings::save(['download_url' => 'https://mirror.example.com']);
        $url = $this->link();
        $this->assertStringStartsWith('https://mirror.example.com'.$path, $url);
        $this->assertSame('hello', $this->get($url)->assertOk()->streamedContent());
        $this->get($url)->assertForbidden();
    }

    public function test_busy_limit_disconnect_and_expiry(): void
    {
        config(['proxmotion.backups.downloads' => 1]);
        $this->app->instance(BackupDownloads::class, new class extends BackupDownloads
        {
            protected function disconnected(): bool
            {
                return true;
            }
        });
        $response = $this->get($this->link())->assertOk();
        $url = $this->link();
        $this->get($url)->assertStatus(503);
        $this->assertSame('', $response->streamedContent());
        $this->assertFalse($this->backup->isPinned());
        $this->travel(61)->seconds();
        $this->get($url)->assertForbidden();
    }

    public function test_revocation_ownership_and_termination_are_checked_again(): void
    {
        $url = $this->link();
        $this->server->forceFill(['billing_system_id' => BillingSystem::factory()->create()->id])->save();
        $this->get($url)->assertForbidden();
        $this->server->forceFill(['billing_system_id' => $this->billingSystem->id, 'status' => ServerStatus::Terminated])->save();
        $this->get($url)->assertForbidden();
        $this->api('POST', $this->url.'/download')->assertUnprocessable();
        $this->server->forceFill(['status' => ServerStatus::Active])->save();
        $this->token->forceFill(['revoked_at' => now()])->save();
        $this->get($url)->assertForbidden();
    }

    public function test_billing_boundaries_and_unavailable_sources(): void
    {
        [, $other] = $this->issueToken(billingSystem: BillingSystem::factory()->create());
        [, $wrong] = $this->issueToken([ApiScope::CatalogRead]);
        foreach ([['POST', 'download'], ['POST', 'exports'], ['GET', 'exports']] as [$method,$path]) {
            $uri = $this->url.'/'.$path;
            $this->api($method, $uri, [], 'invalid')->assertUnauthorized();
            $this->api($method, $uri, [], $wrong)->assertForbidden();
            $this->api($method, $uri, [], $other)->assertNotFound();
            $this->api($method, str_replace($this->backup->uuid, (string) Str::uuid(), $uri))->assertNotFound();
        }
        $this->api('POST', $this->url.'/download', ['export' => (string) Str::uuid()])->assertNotFound();
        $this->api('POST', $this->url.'/exports', ['target' => (string) Str::uuid()])->assertNotFound();
        $this->archiveStorage->forceFill(['type' => 'pbs'])->save();
        $this->api('GET', dirname($this->url))->assertJsonPath('data.backups.0.download_unavailable_reason', 'backup_export_unavailable');
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertUnprocessable()->assertJsonPath('error', 'backup_export_unavailable');
        $this->api('POST', $this->url.'/download')->assertUnprocessable();
        $this->package->forceFill(['backup_targets' => []])->save();
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertNotFound();
    }

    public function test_path_and_server_identity(): void
    {
        $file = BackupReader::file($this->backup);
        foreach (['../'.$file, $file.'.log', $file."\n", str_replace('-'.$this->backup->vmid.'-', '-999999-', $file)] as $bad) {
            $this->backup->volume = 'archive:backup/'.$bad;
            $this->assertNull(BackupReader::file($this->backup));
        }
        $this->backup->refresh();
        rename($this->path, $this->path.'.other');
        symlink($this->path.'.other', $this->path);
        $this->get($this->link())->assertStatus(503);
        $this->assertFalse($this->backup->isPinned());
        $this->expectException(RuntimeException::class);
        StorageConnection::verify('ssh-ed25519 '.base64_encode('key'), 'SHA256:wrong');
    }

    public function test_local_and_metadata_addresses_never_reach_a_client(): void
    {
        foreach (['127.0.0.1', '169.254.169.254', '::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', '0.0.0.0', 'fe80::1', '168.63.129.16', '100.100.100.200'] as $ip) {
            try {
                StorageConnection::address($ip);
                $this->fail($ip);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // A NAS or MinIO of the administrator is usually on a private network.
        foreach (['10.20.0.5', '192.168.1.10', 'fd12:3456::5', '192.0.2.10'] as $ip) {
            $this->assertSame($ip, StorageConnection::address($ip));
        }
        $this->assertSame('[2001:db8::5]', StorageConnection::literal('2001:db8::5'));
        $this->assertSame('192.0.2.10', StorageConnection::literal('192.0.2.10'));
    }

    public function test_resumes_verifies_downloads_and_prunes(): void
    {
        $driver = $this->fakeDriver();
        $data = str_repeat('a', 8388608).'end';
        file_put_contents($this->path, $data);
        $this->backup->forceFill(['size_bytes' => strlen($data)])->save();
        $this->api('GET', dirname($this->url))->assertJsonPath('data.export_targets.0', $this->target->label())->assertJsonPath('data.backups.0.downloadable', true);
        $request = fn () => $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid], headers: ['Idempotency-Key' => 'copy']);
        $uuid = $request()->assertAccepted()->json('data.id');
        $request()->assertAccepted()->assertJsonPath('data.id', $uuid);
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertConflict();
        $this->api('POST', $this->url.'/download', ['export' => $uuid])->assertConflict()->assertJsonPath('error', 'backup_export_not_ready');
        $export = BackupExport::query()->sole();
        $this->assertTrue($this->backup->isPinned());
        for ($i = 0; $i < 4; $i++) {
            (new CopyBackup($export->id))->handle(app(BackupExports::class));
            $export->refresh();
            $this->assertSame($i === 3 ? 'completed' : 'running', $export->status);
        }
        $this->assertSame(hash('sha256', $data), $export->sha256);
        $this->assertFalse($this->backup->isPinned());
        $this->api('GET', $this->url.'/exports')->assertJsonPath('data.0.status', 'completed')->assertDontSee('fixture-credential');
        $link = $this->api('POST', $this->url.'/download', ['export' => $uuid])->assertCreated()->json('data.url');
        $response = $this->get($link)->assertOk();
        $export->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->artisan('backups:prune-exports')->assertSuccessful();
        $this->assertSame('completed', $export->refresh()->status);
        $this->assertSame($data, $response->streamedContent());
        $this->travel(2)->days();
        $this->artisan('backups:prune-exports')->assertSuccessful();
        $this->assertSame('deleted', $export->refresh()->status);
        $this->assertSame('', $driver->data);
    }

    public function test_failed_copy_is_cleaned_and_recovers_without_secrets(): void
    {
        $driver = $this->fakeDriver();
        $driver->broken = true;
        $request = fn () => $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertAccepted();
        $request();
        $export = BackupExport::query()->sole();
        (new CopyBackup($export->id, 2))->handle(app(BackupExports::class));
        $this->assertSame('', $driver->data);
        $this->assertSame('backup_export_failed', $export->refresh()->error);
        $this->assertDatabaseHas('error_groups', ['code' => 'backup_export_failed', 'recovered_at' => null]);
        $driver->broken = false;
        $request();
        $new = BackupExport::query()->latest('id')->firstOrFail();
        // With time left, one job copies and verifies.
        config(['proxmotion.backups.copy_seconds' => 20]);
        (new CopyBackup($new->id))->handle(app(BackupExports::class));
        $this->assertSame('completed', $new->refresh()->status);
        $this->assertNotNull(DB::table('error_groups')->where('code', 'backup_export_failed')->value('recovered_at'));
        foreach (['audit_logs', 'tasks', 'backup_targets', 'backup_exports', 'error_groups'] as $table) {
            $this->assertStringNotContainsString('fixture-credential', DB::table($table)->get()->toJson());
        }
    }

    public function test_admin_scope_permissions_and_hidden_config(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::BackupTargetsManage])->create(['scope_all' => false]));
        $this->post('/admin/backup-targets')->assertForbidden();
        $this->post('/admin/servers/'.$this->server->uuid.'/backups/'.$this->backup->uuid.'/download')->assertForbidden();
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->get('/admin/backup-targets')->assertOk()->assertDontSee('fixture-credential');
        $this->patch('/admin/storages/'.$this->archiveStorage->id.'/reader', ['type' => 'sftp'])->assertSessionHasErrors('fingerprint');
        $this->post('/admin/backup-targets', ['type' => 's3', 'endpoint' => 'http://example.com'])->assertSessionHasErrors('endpoint');
        $this->assertArrayNotHasKey('reader_config', $this->archiveStorage->toArray());
    }

    public function test_a_backup_being_copied_is_not_replaced(): void
    {
        $driver = $this->fakeDriver();
        $this->backup->forceFill(['kind' => BackupKind::Scheduled])->save();
        $list = dirname($this->url);
        $this->api('GET', $list)->assertJsonPath('data.replaces.id', $this->backup->uuid);

        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertAccepted();
        $this->api('GET', $list)->assertJsonPath('data.replaces', null);
        $this->api('POST', $list)->assertConflict()->assertJsonPath('error', 'backup_pinned');
        $this->assertModelExists($this->backup);

        config(['proxmotion.backups.copy_seconds' => 20]);
        (new CopyBackup(BackupExport::query()->sole()->id))->handle(app(BackupExports::class));
        $this->assertSame('hello', $driver->data);
        $this->api('POST', $list)->assertAccepted();
        $this->assertModelMissing($this->backup);
        // The copy outlives its source.
        $this->assertSame(['completed', null], [BackupExport::query()->sole()->status, BackupExport::query()->sole()->backup_id]);
    }

    public function test_per_server_limit_and_suspended_server(): void
    {
        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();
        $this->api('POST', $this->url.'/download')->assertUnprocessable();
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertUnprocessable();
        $this->server->forceFill(['status' => ServerStatus::Active])->save();
        foreach (range(1, 4) as $attempt) {
            $this->link();
        }
        $this->api('POST', $this->url.'/download')->assertTooManyRequests();
    }

    public function test_reader_permissions_admin_link_and_secret_redaction(): void
    {
        $reader = '/admin/storages/'.$this->archiveStorage->id.'/reader';
        $adminUrl = '/admin/servers/'.$this->server->uuid.'/backups/'.$this->backup->uuid.'/download';
        $this->actingAs(User::factory()->withTwoFactor()->withoutRole()->create());
        $this->patch($reader)->assertForbidden();
        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner);
        $response = $this->post($adminUrl, [], ['X-Inertia' => 'true'])->assertStatus(409);
        $link = $response->headers->get('X-Inertia-Location');
        $this->assertNotNull($link);
        $this->assertSame('hello', $this->get($link)->streamedContent());
        $this->post('/admin/storages/'.$this->archiveStorage->id.'/test-reader')->assertRedirect();
        $this->patch($reader, [
            'type' => 'sftp', 'host' => 'storage.example.com', 'port' => 22, 'username' => 'archive',
            'password' => 'reader-credential', 'fingerprint' => 'SHA256:'.str_repeat('a', 43), 'base' => '/archives',
        ])->assertSessionHasNoErrors();
        $this->assertSame('reader-credential', $this->archiveStorage->refresh()->reader_config['password']);
        $this->assertStringNotContainsString('reader-credential', $this->archiveStorage->getRawOriginal('reader_config'));
        $this->get('/admin/clusters/'.$this->server->cluster->uuid)->assertOk()->assertDontSee('reader-credential');
        $this->assertDatabaseHas('audit_logs', ['action' => 'storage.reader_changed']);
        $this->assertStringNotContainsString('reader-credential', DB::table('audit_logs')->get()->toJson());
    }

    public function test_failed_checksum_and_abandoned_export_are_cleaned(): void
    {
        $driver = $this->fakeDriver();
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertAccepted();
        $export = BackupExport::query()->sole();
        $job = new CopyBackup($export->id, 2);
        $job->handle(app(BackupExports::class));
        $driver->data = 'other';
        $job->handle(app(BackupExports::class));
        $this->assertSame('failed', $export->refresh()->status);
        $this->assertSame('', $driver->data);
        $this->api('POST', $this->url.'/download', ['export' => $export->uuid])->assertUnprocessable();
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertAccepted();
        $this->travel(3)->hours();
        $this->artisan('backups:prune-exports')->assertSuccessful();
        $this->assertFalse($this->backup->isPinned());
    }

    public function test_a_lost_answer_to_the_completion_does_not_fail_the_copy(): void
    {
        $driver = $this->fakeDriver();
        $driver->loseAnswer = true;
        $this->api('POST', $this->url.'/exports', ['target' => $this->target->uuid])->assertAccepted();
        $export = BackupExport::query()->sole();
        config(['proxmotion.backups.copy_seconds' => 20]);

        (new CopyBackup($export->id))->handle(app(BackupExports::class));
        $this->assertSame(['running', 5], [$export->refresh()->status, $export->bytes_done]);
        $this->assertSame(1, $driver->writes);

        (new CopyBackup($export->id, 1))->handle(app(BackupExports::class));
        $this->assertSame(['completed', hash('sha256', 'hello')], [$export->refresh()->status, $export->sha256]);
        $this->assertSame([1, 2], [$driver->writes, $driver->completions]);
    }

    public function test_pruning_ends_when_many_copies_cannot_be_removed(): void
    {
        $driver = $this->fakeDriver();
        $driver->stuck = true;
        $rows = array_map(fn () => [
            'uuid' => (string) Str::uuid(), 'backup_id' => $this->backup->id, 'backup_target_id' => $this->target->id, 'server_id' => $this->server->id,
            'status' => 'completed', 'size_bytes' => 5, 'expires_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ], range(1, 1001));
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('backup_exports')->insert($chunk);
        }

        $this->artisan('backups:prune-exports')->assertSuccessful();

        $this->assertSame(1001, $driver->removals);
        $this->assertSame(1001, BackupExport::query()->where('status', 'completed')->count());
    }

    private function fakeDriver(): FakeExportDriver
    {
        $driver = new FakeExportDriver;
        $drivers = $this->createStub(ExportDrivers::class);
        $drivers->method('for')->willReturn($driver);
        $this->app->instance(ExportDrivers::class, $drivers);

        return $driver;
    }
}

final class FakeExportDriver implements ExportDriver
{
    public string $data = '';

    public bool $broken = false;

    /** The first completion works, but its answer never arrives. */
    public bool $loseAnswer = false;

    public bool $stuck = false;

    public int $writes = 0;

    public int $completions = 0;

    public int $removals = 0;

    public function write(int $part, int $offset, $stream): void
    {
        $this->writes++;
        $this->data = substr($this->data, 0, $offset).stream_get_contents($stream);
        if ($this->broken) {
            throw new RuntimeException('fixture-credential');
        }
    }

    public function open(): Archive
    {
        return new Archive(strlen($this->data), fn (int $offset, int $length) => substr($this->data, $offset, $length));
    }

    public function complete(): void
    {
        if (++$this->completions === 1 && $this->loseAnswer) {
            throw new RuntimeException;
        }
    }

    public function remove(): void
    {
        // More than there are copies: paging went round in circles.
        if (++$this->removals > 2000) {
            throw new \Error('Pruning does not end.');
        }
        if ($this->stuck) {
            throw new RuntimeException;
        }
        $this->data = '';
    }
}
