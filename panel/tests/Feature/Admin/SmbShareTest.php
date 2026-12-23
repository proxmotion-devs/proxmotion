<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Backups\BackupReader;
use App\Domain\Backups\SmbExport;
use App\Domain\Backups\SmbShare;
use App\Domain\PanelBackups\PanelBackupStore;
use App\Domain\Settings\Connections;
use App\Models\Backup;
use App\Models\BackupExport;
use App\Models\BackupTarget;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Support\FakeSmbShare;
use Tests\TestCase;
use Throwable;

/** Windows and NAS shares as a place for copies and as a reader (docs/adr/0084). */
final class SmbShareTest extends TestCase
{
    use RefreshDatabase;

    private const array SHARE = ['host' => '192.0.2.40', 'share' => 'Backups 2026', 'base' => 'panel/copies', 'domain' => '', 'username' => 'nas', 'password' => 'share-secret'];

    protected function setUp(): void
    {
        parent::setUp();
        FakeSmbShare::reset();
        $this->app->bind(SmbShare::class, static fn ($app, array $with): SmbShare => new FakeSmbShare($with['config']));
    }

    private function owner(): static
    {
        return $this->actingAs(User::factory()->withTwoFactor()->create())->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_the_connection_keeps_its_password_and_drops_it_for_another_server(): void
    {
        $page = route('admin.settings.connections.edit', 'smb');
        $save = route('admin.settings.connections.update', 'smb');
        $this->owner()->put($save, ['password' => ''] + self::SHARE)->assertSessionHasErrors('password');
        $this->put($save, self::SHARE)->assertSessionHasNoErrors();
        $body = $this->get($page)->assertOk()->assertInertia(fn (Assert $p) => $p->where('values.share', 'Backups 2026')->where('secrets', ['password']))->getContent();
        $this->assertStringNotContainsString('share-secret', (string) $body);

        $this->put($save, ['password' => '', 'base' => 'other'] + self::SHARE)->assertSessionHasNoErrors();
        $this->assertSame('share-secret', Connections::saved('smb')['password'] ?? null);
        $this->put($save, ['password' => '', 'host' => '192.0.2.41'] + self::SHARE)->assertSessionHasErrors('password');

        FakeSmbShare::$installed = false;
        $this->put($save, self::SHARE)->assertSessionHasErrors('host');
    }

    public function test_paths_that_leave_the_share_are_refused(): void
    {
        foreach (['share' => ['', 'a/b', 'a\\b', "a\0b", 'a?'], 'base' => ['..', 'a/../b', './a', 'a\\b', 'a//b', "a\nb"], 'host' => ['a/b', 'user@host', '', '127.0.0.1', '169.254.169.254']] as $field => $values) {
            foreach ($values as $value) {
                $this->owner()->put(route('admin.settings.connections.update', 'smb'), [$field => $value] + self::SHARE)->assertSessionHasErrors($field);
            }
        }

        $this->expectException(RuntimeException::class);
        // The real one, without an extension or a server behind it.
        (new SmbShare(['host' => '127.0.0.1'] + self::SHARE))->size('x');
    }

    public function test_panel_backups_are_written_read_back_and_deleted(): void
    {
        $directory = sys_get_temp_dir().'/pmx-smb-'.bin2hex(random_bytes(4));
        config(['proxmotion.panel_backups.directory' => $directory]);
        $store = app(PanelBackupStore::class);
        $this->assertFalse($store->isConfigured('smb'));
        Connections::save('smb', self::SHARE);

        try {
            $this->assertNull($store->test('smb'));
            $this->assertSame([], FakeSmbShare::$files);

            $name = 'proxmotion-20261223T100000Z-'.Str::uuid().'.pmxbackup';
            $content = random_bytes(9 * 1024 * 1024);
            File::ensureDirectoryExists($directory);
            File::put($directory.'/'.$name, $content);
            $store->upload('smb', $name);
            $this->assertSame(['192.0.2.40/Backups 2026/panel/copies/'.$name], array_keys(FakeSmbShare::$files));
            File::delete($directory.'/'.$name);
            $this->assertTrue(File::get($store->fetch('smb', $name)) === $content);
            $store->delete('smb', $name);
            $this->assertSame([], FakeSmbShare::$files);

            // What arrived of a copy that did not fit is removed.
            FakeSmbShare::$room = 1000;
            File::put($directory.'/'.$name, $content);
            $this->assertThrows(fn () => $store->upload('smb', $name), Throwable::class);
            $this->assertSame([], FakeSmbShare::$files);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_a_copy_goes_to_the_share_and_is_removed(): void
    {
        $this->owner()->post(route('admin.backup-targets.store'), ['type' => 'smb', 'name' => 'NAS', 'customers' => true, 'is_active' => true, 'retention_days' => null] + self::SHARE)->assertSessionHasNoErrors();
        $target = BackupTarget::query()->sole();
        $this->assertSame('share-secret', $target->config['password']);
        $this->assertStringNotContainsString('share-secret', (string) $this->get(route('admin.backup-targets.index'))->getContent());

        $export = new BackupExport;
        $export->forceFill(['server_id' => Server::factory()->create()->id, 'backup_target_id' => $target->id, 'status' => 'running', 'size_bytes' => 24, 'bytes_done' => 0, 'checkpoint' => []])->save();
        $driver = new SmbExport($export);

        foreach ([0 => 'first piece|', 12 => 'second piece'] as $offset => $bytes) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $driver->write(1, $offset, $stream);
            $offset === 0 && $this->assertThrows(fn () => $driver->open(), Throwable::class);
        }

        $driver->complete();
        $this->assertSame('second', $driver->open()->read(12, 6));
        $driver->remove();
        $driver->remove();
        $this->assertSame([], FakeSmbShare::$files);
    }

    public function test_an_archive_is_read_from_the_share_proxmox_writes_to(): void
    {
        $server = Server::factory()->create();
        $storage = new Storage;
        $storage->forceFill(['node_id' => $server->node_id, 'name' => 'nas', 'type' => 'cifs', 'content' => ['backup'], 'use_for_backups' => true, 'is_available' => true])->save();
        $this->owner()->patch(route('admin.storages.reader', $storage), ['type' => 'smb', 'base' => ''] + self::SHARE)->assertSessionHasNoErrors();

        $file = "vzdump-qemu-{$server->vmid}-2026_12_23-10_00_00.vma.zst";
        $backup = new Backup;
        $backup->forceFill(['server_id' => $server->id, 'cluster_id' => $server->node?->cluster_id, 'node_id' => $server->node_id, 'storage' => 'nas', 'volume' => 'nas:backup/'.$file, 'vmid' => $server->vmid, 'kind' => 'manual', 'hostname' => $server->hostname, 'size_bytes' => 7, 'disk_mib' => 10240])->save();
        FakeSmbShare::$files['192.0.2.40/Backups 2026/dump/'.$file] = 'archive';
        $this->assertTrue(BackupReader::available($backup));
        $this->assertSame('chive', BackupReader::open($backup)->read(2, 5));

        FakeSmbShare::$files['192.0.2.40/Backups 2026/dump/'.$file] = 'another';
        $backup->size_bytes = 8;
        $this->assertThrows(fn () => BackupReader::open($backup), RuntimeException::class);
    }
}
