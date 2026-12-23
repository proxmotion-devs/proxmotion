<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Backups\BackupDownloads;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PharData;

/** Downloads from a Proxmox Backup Server (docs/adr/0085). */
final class PbsDownloadTest extends ApiTestCase
{
    private const string TIME = '2026-12-23T01:02:03Z';

    private Server $server;

    private Backup $backup;

    private Storage $archives;

    private string $url;

    /** @var array<string, string> What the backup server holds, by file name */
    private array $files = [];

    /** @var array<string, mixed> */
    private array $changes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->package->forceFill(['backup_slots' => 1])->save();
        $this->archives = $this->node->storages()->forceCreate(['name' => 'pbs', 'type' => 'pbs', 'content' => ['backup'], 'use_for_backups' => true, 'is_available' => true]);
        $this->server = $this->provisionedServer();
        $this->url = "/api/v1/servers/{$this->server->uuid}/backups";
        $this->api('POST', $this->url)->assertAccepted();
        $this->backup = Backup::query()->sole();
        $this->backup->forceFill(['volume' => "pbs:backup/vm/{$this->backup->vmid}/".self::TIME])->save();
        $this->files = ['drive-scsi0.img' => str_repeat("disk\0", 300000), 'drive-efidisk0.img' => str_repeat('e', 512)];
        // The fake Proxmox answers every address, so this one starts anew.
        Http::swap(new Factory);
        Http::fake(['https://192.0.2.60:8007/*' => fn (Request $request) => $this->answer($request)]);
        Http::preventStrayRequests();
    }

    private function answer(Request $request): mixed
    {
        $this->assertSame('PBSAPIToken=panel@pbs!download:token-secret', $request->header('Authorization')[0]);
        $this->assertSame('customers/a', $request->data()['ns']);
        $this->assertSame((string) $this->backup->vmid, $request->data()['backup-id']);

        if (str_contains($request->url(), '/download-decoded')) {
            $this->assertSame(strtotime(self::TIME), (int) $request->data()['backup-time']);

            return Http::response($this->files[basename($request->data()['file-name'], '.fidx')]);
        }

        $snapshot = ['backup-type' => 'vm', 'backup-id' => (string) $this->backup->vmid, 'backup-time' => strtotime(self::TIME)];
        $files = [['filename' => 'qemu-server.conf.blob', 'size' => 400, 'crypt-mode' => 'none']];
        foreach ($this->files as $name => $content) {
            $files[] = $this->changes + ['filename' => $name.'.fidx', 'size' => strlen($content), 'crypt-mode' => 'none'];
        }

        return Http::response(['data' => [
            ['backup-time' => 1, 'files' => [['filename' => 'drive-scsi1.img.fidx', 'size' => 9]]] + $snapshot,
            $snapshot + ['files' => $files],
        ]]);
    }

    private function reader(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());
        $this->patch("/admin/storages/{$this->archives->id}/reader", [
            'type' => 'pbs', 'host' => '192.0.2.60', 'port' => 8007, 'datastore' => 'main', 'namespace' => 'customers/a',
            'username' => 'panel@pbs!download', 'password' => 'token-secret', 'fingerprint' => implode(':', array_fill(0, 32, 'AB')),
        ])->assertSessionHasNoErrors();
        $this->archives->refresh();
    }

    private function link(): string
    {
        return $this->api('POST', "{$this->url}/{$this->backup->uuid}/download")->assertCreated()->json('data.url');
    }

    public function test_the_disks_arrive_as_one_archive(): void
    {
        $this->api('GET', $this->url)->assertJsonPath('data.backups.0.downloadable', false);
        $this->reader();
        $this->api('GET', $this->url)->assertJsonPath('data.backups.0.downloadable', true)->assertJsonPath('data.backups.0.exportable', false);

        $response = $this->get($this->link())->assertOk()->assertHeaderMissing('Content-Length');
        $this->assertStringContainsString('.tar.gz', (string) $response->headers->get('Content-Disposition'));
        $this->assertTrue($this->backup->isPinned());
        $path = tempnam(sys_get_temp_dir(), 'pmx').'.tar.gz';

        try {
            file_put_contents($path, $response->streamedContent());
            $archive = new PharData($path);
            $this->assertCount(2, $archive);
            foreach ($this->files as $name => $content) {
                $this->assertTrue($archive[$name]->getContent() === $content, $name);
            }
        } finally {
            @unlink($path);
            @unlink(substr($path, 0, -7));
        }

        $this->assertFalse($this->backup->isPinned());
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.download_finished', 'result' => 'succeeded']);
    }

    public function test_a_disk_that_ends_early_gives_a_broken_archive(): void
    {
        $this->reader();
        $this->changes = ['size' => 5_000_000];
        $downloads = new class extends BackupDownloads
        {
            public bool $cut = false;

            protected function cut(): void
            {
                $this->cut = true;
            }
        };
        $this->app->instance(BackupDownloads::class, $downloads);
        $content = $this->get($this->link())->assertOk()->streamedContent();
        $this->assertFalse(@gzdecode($content));
        $this->assertTrue($downloads->cut);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.download_finished', 'result' => 'failed']);
    }

    public function test_encrypted_backups_and_other_volumes_are_refused(): void
    {
        $this->reader();
        $this->changes = ['crypt-mode' => 'encrypt'];
        $this->get($this->link())->assertStatus(503);

        foreach (["pbs:backup/ct/{$this->backup->vmid}/".self::TIME, 'pbs:backup/vm/1/'.self::TIME, "pbs:backup/vm/{$this->backup->vmid}/../x", "other:backup/vm/{$this->backup->vmid}/".self::TIME] as $volume) {
            $this->backup->forceFill(['volume' => $volume])->save();
            $this->api('GET', $this->url)->assertJsonPath('data.backups.0.downloadable', false);
        }
    }

    public function test_the_reader_fits_the_storage_and_keeps_its_secret(): void
    {
        $this->reader();
        $reader = "/admin/storages/{$this->archives->id}/reader";
        $this->post("/admin/storages/{$this->archives->id}/test-reader")->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->files = [];
        $this->post("/admin/storages/{$this->archives->id}/test-reader")->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->patch($reader, ['type' => 'mount', 'base' => '/srv/archives'])->assertSessionHasErrors('type');
        $this->patch($reader, ['type' => 'pbs', 'host' => 'a/b', 'port' => 0, 'datastore' => '../x', 'namespace' => 'a//b', 'username' => 'panel@pbs', 'password' => "a\nb", 'fingerprint' => 'AB'])
            ->assertSessionHasErrors(['host', 'port', 'datastore', 'namespace', 'username', 'password', 'fingerprint']);
        $this->archives->forceFill(['type' => 'nfs'])->save();
        $this->patch($reader, ['type' => 'pbs'])->assertSessionHasErrors('type');

        $this->assertStringNotContainsString('token-secret', $this->archives->getRawOriginal('reader_config'));
        $this->get('/admin/clusters/'.$this->server->cluster->uuid)->assertDontSee('token-secret');
        $this->assertStringNotContainsString('token-secret', DB::table('audit_logs')->get()->toJson());
    }
}
