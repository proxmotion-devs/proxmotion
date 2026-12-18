<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/**
 * The storage section of the dashboard and the servers of each storage on
 * the node page.
 */
class StorageOverviewTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private const int GIB = 1024 ** 3;

    private Cluster $cluster;

    private Node $pve1;

    private Node $pve2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->fakeProxmox([
            '*/api2/json/nodes/*/status' => $this->proxmoxFixture('node-status'),
            '*/api2/json/nodes/*/rrddata?timeframe=*' => $this->proxmoxFixture('node-rrddata-hour'),
            '*/api2/json/cluster/tasks' => $this->proxmoxFixture('cluster-tasks'),
        ]);
        app(ClusterSynchronizer::class)->sync($this->cluster);
        app(LiveMetrics::class)->collectAll();
        $this->actingAs(User::factory()->withTwoFactor()->create());

        $this->pve1 = $this->cluster->nodes()->where('name', 'pve1')->sole();
        $this->pve2 = $this->cluster->nodes()->where('name', 'pve2')->sole();
        // Only the storages of this test.
        Storage::query()->delete();
    }

    private function storage(Node $node, string $name, int $totalGib, int $usedGib, bool $shared = false, bool $available = true): Storage
    {
        $storage = new Storage;
        $storage->forceFill([
            'node_id' => $node->id,
            'name' => $name,
            'type' => $shared ? 'nfs' : 'lvmthin',
            'content' => ['images'],
            'is_shared' => $shared,
            'is_available' => $available,
            'use_for_servers' => true,
            'total_bytes' => $totalGib * self::GIB,
            'used_bytes' => $usedGib * self::GIB,
            'health' => StorageHealth::Ok,
        ])->save();

        return $storage;
    }

    private function server(Node $node, Storage $storage, int $diskGib, ServerStatus $status = ServerStatus::Active): Server
    {
        return Server::factory()->for($node)->create(['storage_id' => $storage->id, 'disk_mib' => $diskGib * 1024, 'status' => $status]);
    }

    public function test_the_dashboard_adds_up_the_storages_and_counts_shared_ones_once(): void
    {
        $local1 = $this->storage($this->pve1, 'local-lvm', 100, 40);
        $local2 = $this->storage($this->pve2, 'local-lvm', 100, 90);
        $nfs1 = $this->storage($this->pve1, 'nfs', 1000, 100, shared: true);
        $nfs2 = $this->storage($this->pve2, 'nfs', 1000, 100, shared: true);
        $this->server($this->pve1, $local1, 20);
        $this->server($this->pve1, $nfs1, 10);
        $this->server($this->pve2, $nfs2, 30);
        // Terminated servers hold no disk any more.
        $this->server($this->pve1, $local1, 50, ServerStatus::Terminated);
        $disks = NodeDisk::query()->where('is_present', true)->count();

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storage.totals.storages', 3)
            ->where('storage.totals.total_bytes', 1200 * self::GIB)
            ->where('storage.totals.used_bytes', 230 * self::GIB)
            ->where('storage.totals.free_bytes', 970 * self::GIB)
            ->where('storage.totals.servers', 3)
            ->where('storage.totals.allocated_bytes', 60 * self::GIB)
            ->where('storage.totals.disks', $disks)
            // Fullest first.
            ->where('storage.storages.0.name', 'local-lvm')
            ->where('storage.storages.0.node.name', 'pve2')
            ->where('storage.storages.1.node.name', 'pve1')
            ->where('storage.storages.1.server_count', 1)
            ->where('storage.storages.2.name', 'nfs')
            ->where('storage.storages.2.node', null)
            ->where('storage.storages.2.server_count', 2)
            ->where('storage.storages.2.allocated_bytes', 40 * self::GIB)
            // The nodes' own room: local storages only.
            ->where('storage.nodes.0.name', 'pve1')
            ->where('storage.nodes.0.total_bytes', 100 * self::GIB)
            ->where('storage.nodes.0.used_bytes', 40 * self::GIB)
            ->where('storage.nodes.1.used_bytes', 90 * self::GIB)
            ->where('storageThresholds.warning', 85));
    }

    public function test_one_node_shows_only_its_storages_and_unavailable_ones_count_nothing(): void
    {
        $this->storage($this->pve1, 'local-lvm', 100, 40);
        $this->storage($this->pve1, 'broken', 500, 0, available: false);
        $this->storage($this->pve2, 'local-lvm', 100, 90);

        $this->get(route('admin.dashboard', ['scope' => $this->pve1->uuid]))->assertInertia(fn (Assert $page) => $page
            ->where('storage.totals.storages', 2)
            ->where('storage.totals.total_bytes', 100 * self::GIB)
            ->has('storage.nodes', 1));
    }

    public function test_storages_of_one_file_system_count_once(): void
    {
        $this->storage($this->pve1, 'local', 50, 20);
        $this->storage($this->pve1, 'backups-dir', 50, 20);
        $this->storage($this->pve1, 'local-lvm', 100, 40);

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storage.totals.storages', 3)
            ->where('storage.totals.total_bytes', 150 * self::GIB)
            ->where('storage.nodes.0.total_bytes', 150 * self::GIB)
            ->where('storage.storages.0.name', 'backups-dir')
            ->where('storage.storages.0.same_as', null)
            ->where('storage.storages.1.name', 'local')
            ->where('storage.storages.1.same_as', 'backups-dir'));
    }

    public function test_equal_local_storages_of_two_nodes_both_count(): void
    {
        // Two fresh disks of the same size: nothing used, and on different nodes.
        $this->storage($this->pve1, 'local-lvm', 100, 0);
        $this->storage($this->pve2, 'local-lvm', 100, 0);
        // Same size and use on two nodes: still two disks.
        $this->storage($this->pve1, 'data', 50, 10);
        $this->storage($this->pve2, 'data', 50, 10);

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storage.totals.total_bytes', 300 * self::GIB)
            ->where('storage.nodes.0.total_bytes', 150 * self::GIB)
            ->where('storage.nodes.1.total_bytes', 150 * self::GIB));
    }

    public function test_a_shared_storage_shows_the_worst_health_any_node_sees(): void
    {
        // pve1 still reads it; pve2 lost it.
        $this->pve2->forceFill(['status' => NodeStatus::Online])->save();
        $this->storage($this->pve1, 'nfs', 1000, 100, shared: true)->forceFill(['health' => StorageHealth::Warning, 'health_problems' => ['first']])->save();
        $this->storage($this->pve2, 'nfs', 1000, 100, shared: true, available: false)->forceFill(['health' => StorageHealth::Critical, 'health_problems' => ['lost']])->save();

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storage.storages', fn ($storages) => collect($storages)->firstWhere('name', 'nfs')['health'] === 'critical'
                && collect($storages)->firstWhere('name', 'nfs')['health_problems'] === ['lost'])
            ->where('alerts', fn ($alerts) => collect($alerts)->firstWhere('key', 'storage')['level'] === 'critical'
                && collect($alerts)->firstWhere('key', 'storage')['count'] === 1));
    }

    public function test_a_shared_storage_on_a_nodes_disk_never_takes_the_nodes_room(): void
    {
        // "a-nfs" sorts first, but the node keeps its local storage.
        $this->storage($this->pve1, 'a-nfs', 50, 20, shared: true);
        $this->storage($this->pve1, 'local', 50, 20);

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storage.totals.total_bytes', 50 * self::GIB)
            ->where('storage.nodes.0.total_bytes', 50 * self::GIB)
            ->where('storage.storages', fn ($storages) => collect($storages)->firstWhere('name', 'a-nfs')['same_as'] === 'local'));
    }

    public function test_the_node_page_lists_the_servers_of_each_storage(): void
    {
        $local = $this->storage($this->pve1, 'local-lvm', 100, 40);
        $this->storage($this->pve1, 'empty', 100, 0);
        $server = $this->server($this->pve1, $local, 20);
        $this->server($this->pve1, $local, 50, ServerStatus::Terminated);

        $this->get(route('admin.nodes.show', $this->pve1))->assertInertia(fn (Assert $page) => $page
            ->where('storages.0.name', 'empty')
            ->where('storages.0.servers', [])
            ->has('storages.1.servers', 1)
            ->where('storages.1.servers.0.uuid', $server->uuid)
            ->where('storages.1.servers.0.disk_bytes', 20 * self::GIB));
    }
}
