<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Access\AccessScope;
use App\Domain\Backups\ServerBackups;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Infrastructure\StorageCapabilities;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/** The panel's backups compared with their storages, and the two pages (docs/adr/0107), as PVE 9.3.1 answers. */
class BackupInventoryTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    private Node $node;

    private Server $server;

    private User $admin;

    /** @var list<array<string, mixed>>|null null: Proxmox does not answer */
    private ?array $listed = [];

    /** @var list<string> */
    private array $privileges = ['VM.Backup'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->fakeProxmox([
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online']]]),
            '*/api2/json/cluster/resources?type=storage' => Http::response(['data' => [
                ['storage' => 'pbs', 'node' => 'pve1', 'plugintype' => 'pbs', 'content' => 'backup', 'shared' => 1, 'status' => 'available', 'disk' => 10, 'maxdisk' => 100],
                ['storage' => 'san', 'node' => 'pve1', 'plugintype' => 'lvm', 'content' => 'images', 'shared' => 0, 'status' => 'available', 'disk' => 10, 'maxdisk' => 100],
            ]]),
            '*/api2/json/storage' => Http::response(['data' => [
                ['storage' => 'pbs', 'type' => 'pbs', 'datastore' => 'main', 'namespace' => 'customers', 'content' => 'backup'],
                ['storage' => 'san', 'type' => 'lvm', 'vgname' => 'san', 'content' => 'images', 'snapshot-as-volume-chain' => 1],
            ]]),
            '*/api2/json/nodes/*/storage/pbs/content?*' => fn () => $this->listed === null
                ? Http::response(['data' => null, 'message' => 'datastore unreachable'], 500) : Http::response(['data' => $this->listed]),
            '*/api2/json/nodes/*/qemu/*/firewall/*' => Http::response(['data' => []]),
            '*/api2/json/access/permissions?*' => fn (Request $request) => Http::response(['data' => [
                (string) $request->data()['path'] => array_fill_keys($this->privileges, 1),
            ]]),
        ]);
        $this->sync();
        $this->node = Node::query()->where('name', 'pve1')->sole();
        $this->server = Server::factory()->create(['node_id' => $this->node->id, 'vmid' => 101, 'hostname' => 'web.example.com', 'backup_slots' => 3]);
    }

    private function sync(int $minutes = 61): void
    {
        $this->travel($minutes)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function backup(string $time = '2026-12-01T01:00:00Z', ?Server $server = null): Backup
    {
        $server ??= $this->server;

        return Backup::query()->forceCreate([
            'server_id' => $server->id, 'cluster_id' => $server->cluster_id, 'node_id' => $server->node_id, 'storage' => 'pbs',
            'volume' => "pbs:backup/vm/{$server->vmid}/{$time}", 'vmid' => $server->vmid, 'kind' => BackupKind::Manual, 'hostname' => $server->hostname, 'disk_mib' => 1024,
        ]);
    }

    /** @return array<string, mixed> */
    private function entry(Backup $backup, ?string $state = null, mixed ...$more): array
    {
        return ['volid' => $backup->volume, 'vmid' => $backup->vmid, 'size' => 2048, 'ctime' => 1, 'format' => 'pbs-vm', 'content' => 'backup',
            ...($state === null ? [] : ['verification' => ['state' => $state, 'upid' => 'UPID:pbs:1']]), ...$more];
    }

    /** @return list<string> */
    private function mails(): array
    {
        return Notification::sent($this->admin, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::StorageUnhealthy)
            ->map(fn (AdminAlert $alert) => implode("\n", $alert->toMail($this->admin)->introLines))->values()->all();
    }

    public function test_the_sync_records_what_the_storage_says_of_each_backup(): void
    {
        [$good, $bad, $new] = [$this->backup('a'), $this->backup('b'), $this->backup('c')];
        $this->listed = [$this->entry($good, 'ok', encrypted: 'ab:cd', protected: 1), $this->entry($bad, 'failed'), $this->entry($new)];
        $this->sync();

        $this->assertSame([true, true, true], [$good->refresh()->verified, $good->is_encrypted, $good->is_protected]);
        $this->assertSame(2048, $good->size_bytes);
        $this->assertFalse($bad->refresh()->verified);
        $this->assertNull($new->refresh()->verified);
        $this->assertNotNull($new->checked_at);
        $this->assertNotNull(ServerBackups::describe($this->server, withStorage: true)[0]['checked_at'] ?? null);
        $this->assertArrayNotHasKey('verified', ServerBackups::describe($this->server)[0], 'Not in the billing API.');

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('The backup of web.example.com from', $mails[0]);
        $this->assertStringContainsString('failed its verification', $mails[0]);
        $this->sync();
        $this->assertCount(1, $this->mails(), 'Named once.');

        // It is asked once an hour, not at every sync.
        $this->listed = [];
        $this->sync(5);
        $this->assertNull($good->refresh()->missing_since);
    }

    public function test_a_backup_gone_from_its_storage_cannot_be_restored_until_it_is_back(): void
    {
        $backup = $this->backup();
        $this->sync();

        $since = $backup->refresh()->missing_since;
        $this->assertNotNull($since);
        $this->assertSame('Proxmox no longer lists this backup on its storage.', ServerBackups::notRestorable($backup, $this->server)?->getMessage());
        $this->assertStringContainsString('is no longer on storage pbs', $this->mails()[0]);
        $this->sync();
        $this->assertEquals($since, $backup->refresh()->missing_since);
        $this->assertCount(1, $this->mails());

        $this->listed = [$this->entry($backup)];
        $this->sync();
        $this->assertNull($backup->refresh()->missing_since);
    }

    public function test_absence_counts_only_where_the_token_would_see_the_backup(): void
    {
        $gone = Server::factory()->create(['node_id' => $this->node->id, 'vmid' => 102, 'status' => ServerStatus::Terminated]);
        $moved = $this->backup('m');
        $moved->forceFill(['vmid' => 555])->save();
        $kept = [$this->backup('a', $gone), $moved];
        $this->sync();
        foreach ($kept as $backup) {
            $this->assertNull($backup->refresh()->missing_since);
        }

        $hidden = $this->backup('h');
        $this->privileges = ['VM.Audit'];
        $this->sync();
        $this->assertNull($hidden->refresh()->missing_since, 'The VM left the pool.');

        $this->privileges = ['VM.Backup'];
        $task = (new Task)->forceFill(['server_id' => $this->server->id, 'type' => TaskType::DeleteBackup, 'status' => TaskStatus::Running, 'steps' => []]);
        $task->save();
        $this->sync();
        $this->assertNull($hidden->refresh()->missing_since, 'A task may be deleting it right now.');
        $task->delete();

        $this->listed = null;
        $this->sync();
        $this->assertNull($hidden->refresh()->missing_since, 'Proxmox did not answer.');
        $this->listed = [];
        $this->sync(5);
        $this->assertNotNull($hidden->refresh()->missing_since, 'Asked again at the next sync.');
        $this->assertSame([], array_filter($this->mails(), fn (string $mail) => str_contains($mail, '555')));
    }

    public function test_the_page_lists_backups_storages_and_late_servers_in_scope(): void
    {
        $this->travelTo('2027-01-10 12:00:00');
        $failed = $this->backup('a');
        $failed->forceFill(['verified' => false, 'label' => '50%_off'])->save();
        $this->backup('b');
        $late = Server::factory()->create(['node_id' => $this->node->id, 'backup_slots' => 1, 'backup_schedule' => BackupSchedule::Daily, 'created_at' => now()->subDays(5), 'hostname' => 'late.example.com']);
        Server::factory()->create(['node_id' => $this->node->id, 'backup_slots' => 1, 'backup_schedule' => BackupSchedule::Daily, 'created_at' => now()->subDay()]);
        Server::factory()->create(['node_id' => $this->node->id, 'backup_slots' => 1, 'backup_schedule' => BackupSchedule::Weekly, 'created_at' => now()->subDays(5)]);
        $this->server->forceFill(['backup_schedule' => BackupSchedule::Daily, 'created_at' => now()->subYear()])->save();

        $page = fn (string $query = '') => $this->actingAs($this->admin)->get('/admin/server-backups'.$query)->assertOk();
        $page()->assertInertia(fn (Assert $page) => $page
            ->component('admin/server-backups/Index')
            ->where('counts', ['all' => 2, 'failed' => 1, 'missing' => 0, 'unverified' => 1, 'terminated' => 0])
            ->has('backups.data', 2)
            ->where('storages.0.name', 'pbs')->where('storages.0.datastore', 'main/customers')->where('storages.0.backups', 2)->where('storages.0.node', null)
            ->has('late.data', 1)->where('late.data.0.uuid', $late->uuid)->where('late.data.0.last_at', null));
        $page('?state=failed')->assertInertia(fn (Assert $page) => $page->has('backups.data', 1)->where('backups.data.0.id', $failed->uuid));
        $page('?search='.urlencode('%_'))->assertInertia(fn (Assert $page) => $page->has('backups.data', 1));
        $page('?storage=other')->assertInertia(fn (Assert $page) => $page->has('backups.data', 0));

        $staff = User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $staff->id, 'scope_type' => AccessScope::NODE, 'scope_id' => Node::factory()->create()->id, 'effect' => AccessScope::INCLUDE]);
        $this->actingAs($staff)->get('/admin/server-backups')->assertInertia(fn (Assert $page) => $page
            ->where('counts.all', 0)->has('backups.data', 0)->has('storages', 0)->has('late.data', 0)->has('clusters', 1)->whereNot('clusters.0.value', $this->cluster->uuid));
        $this->actingAs($staff)->get('/admin/storage-capabilities')->assertForbidden();
    }

    public function test_the_capabilities_follow_the_type_and_the_definition(): void
    {
        $san = Storage::query()->where('name', 'san')->sole();
        $this->assertTrue($san->volume_chains);
        $of = fn (string $type, bool $chains = false) => StorageCapabilities::of((new Storage)->forceFill(['type' => $type, 'content' => ['images'], 'volume_chains' => $chains]));

        $this->assertSame(['no', 'no', null, false], [$of('lvm')['linked_clones'], $of('lvm')['snapshots'], $of('lvm')['rollback'], $of('lvm')['templates']]);
        $this->assertSame(['qcow2', 'newest', true], [$of('lvm', true)['snapshots'], $of('lvm', true)['rollback'], $of('lvm', true)['grows_with_snapshots']]);
        $this->assertSame(['yes', 'any', 'yes', 'raw'], [$of('lvmthin')['snapshots'], $of('lvmthin')['rollback'], $of('lvmthin')['linked_clones'], $of('lvmthin')['offline_copies']]);
        $this->assertSame(['yes', 'newest'], [$of('zfspool')['snapshots'], $of('zfspool')['rollback']]);
        $this->assertSame(['qcow2', 'any'], [$of('nfs')['snapshots'], $of('nfs')['rollback']]);
        $this->assertSame('no', $of('vendor-plugin')['snapshots']);

        $this->actingAs($this->admin)->get('/admin/storage-capabilities')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/storage-capabilities/Index')->has('storages', 2)
            ->where('storages.1.name', 'san')->where('storages.1.nodes', ['pve1'])->where('storages.1.capabilities.snapshots', 'qcow2'));
    }

    public function test_a_list_that_cannot_be_read_says_nothing_about_a_backup(): void
    {
        $backup = $this->backup();

        foreach ([[['size' => 1]], ['volid' => 'x']] as $listed) {
            $this->listed = $listed;
            $this->sync();
            $this->assertNull($backup->refresh()->missing_since);
        }
    }
}
