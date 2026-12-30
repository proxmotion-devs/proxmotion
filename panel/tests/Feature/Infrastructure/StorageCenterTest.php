<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Access\AccessScope;
use App\Domain\Capacity\CapacityForecasts;
use App\Domain\Infrastructure\StorageCapabilities;
use App\Enums\BackupKind;
use App\Enums\CapacityResource;
use App\Enums\NodePoolKind;
use App\Enums\NodeStatus;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Models\Backup;
use App\Models\CapacitySample;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\NodePool;
use App\Models\SanLun;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The page that brings every storage and its parts together (docs/adr/0108). */
class StorageCenterTest extends TestCase
{
    use RefreshDatabase;

    private const int GIB = 1024 ** 3;

    private Cluster $cluster;

    private Node $pve1;

    private Node $pve2;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        [$this->pve1, $this->pve2] = array_map(fn (string $name) => Node::factory()->create(['cluster_id' => $this->cluster->id, 'name' => $name, 'status' => NodeStatus::Online]), ['pve1', 'pve2']);
        $this->actingAs(User::factory()->withTwoFactor()->create());
    }

    /** @param  array<string, mixed>  $more */
    private function storage(Node $node, string $name, int $used, bool $shared = false, array $more = []): Storage
    {
        return Storage::query()->forceCreate([
            'node_id' => $node->id, 'name' => $name, 'type' => $shared ? 'rbd' : 'lvmthin', 'content' => ['images'], 'is_shared' => $shared,
            'is_available' => true, 'total_bytes' => 100 * self::GIB, 'used_bytes' => $used * self::GIB, 'health' => StorageHealth::Ok, ...$more,
        ]);
    }

    /** @return array<string, mixed> */
    private function page(string $query = ''): array
    {
        $props = [];
        $this->get('/admin/storage'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$props): void {
            $page->component('admin/storage/Index');
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    /** @return array<string, int> */
    private static function attention(array $page): array
    {
        return array_filter(array_column($page['sections'], 'attention', 'key'));
    }

    private function sample(Storage $storage, int $daysAgo, int $used): void
    {
        CapacitySample::query()->forceCreate(['day' => now()->subDays($daysAgo)->toDateString(), 'resource' => CapacityResource::DiskUsed, 'subject_id' => $storage->id, 'used' => $used * 1024, 'capacity' => 100 * 1024]);
    }

    public function test_a_shared_storage_counts_once_and_history_adds_the_storages_up(): void
    {
        $ceph = $this->storage($this->pve1, 'ceph', 40, true);
        $peer = $this->storage($this->pve2, 'ceph', 40, true);
        $local = $this->storage($this->pve1, 'local', 10);
        $gone = $this->storage($this->pve1, 'gone', 10, more: ['is_available' => false]);
        foreach (range(0, 20) as $day) {
            $this->sample($ceph, $day, 40 - $day);
        }
        // Kept under another node's row while pve1 was away, as 1.0.9 did.
        $this->sample($peer, 6, 34);
        $this->sample($local, 2, 10);
        $this->sample($gone, 2, 99);
        CapacityForecasts::forget();

        $page = $this->page();
        $this->assertSame(['ceph', 'local'], collect($page['storages'])->pluck('name')->sort()->values()->all(), 'One Proxmox no longer lists is left out.');
        $this->assertSame(2, $page['totals']['storages']);
        $this->assertSame(200 * self::GIB, $page['totals']['total_bytes']);
        $this->assertSame(50 * self::GIB, $page['totals']['used_bytes']);
        $shared = collect($page['storages'])->firstWhere('name', 'ceph');
        $this->assertNull($shared['node']);
        $this->assertSame('growing', $shared['forecast']);
        $this->assertSame(60, $shared['full_in_days']);

        $history = collect($page['history'])->keyBy('day');
        $this->assertCount(21, $history);
        $day = fn (int $ago): int => intdiv($history[now()->subDays($ago)->toDateString()]['used_bytes'], self::GIB);
        // The local storage was read once: its value counts for the days after.
        $this->assertSame([37, 48, 50], [$day(3), $day(2), $day(0)]);
        $this->assertSame([], $page['troubles']);
    }

    public function test_it_gathers_what_is_wrong_and_filters_by_cluster_and_node(): void
    {
        $problem = [['severity' => 'warning', 'message' => ':percent% of its space is used.', 'replace' => ['percent' => 90]]];
        $this->storage($this->pve1, 'full', 90, more: ['health' => StorageHealth::Warning, 'health_problems' => $problem]);
        NodeDisk::query()->forceCreate(['node_id' => $this->pve2->id, 'devpath' => '/dev/sdb', 'health' => StorageHealth::Critical, 'is_present' => true]);
        NodePool::query()->forceCreate(['node_id' => $this->pve2->id, 'kind' => NodePoolKind::Zfs, 'name' => 'tank', 'volume_group' => '', 'devices' => [], 'details' => [], 'health' => StorageHealth::Warning, 'is_present' => true]);
        foreach ([$this->pve1, $this->pve2] as $node) {
            SanLun::query()->forceCreate(['node_id' => $node->id, 'wwid' => '3600a', 'paths' => [], 'in_use' => true, 'health' => StorageHealth::Warning, 'is_present' => true]);
        }
        $this->cluster->forceFill(['ceph_health' => 'HEALTH_WARN', 'ceph_checks' => [['severity' => 'warning', 'message' => '1 osds down']]])->save();
        $server = Server::factory()->create(['node_id' => $this->pve1->id]);
        foreach (['a', 'b'] as $volume) {
            Backup::query()->forceCreate(['server_id' => $server->id, 'cluster_id' => $this->cluster->id, 'node_id' => $this->pve1->id, 'storage' => 'pbs', 'volume' => $volume, 'vmid' => 101,
                'kind' => BackupKind::Manual, 'hostname' => 'web', 'disk_mib' => 1024, 'missing_since' => now()]);
        }

        $all = $this->page();
        $this->assertSame(['disks' => 1, 'pools' => 1, 'san' => 1, 'ceph' => 1, 'backups' => 1], self::attention($all));
        $this->assertSame(6, $all['trouble_count']);
        $this->assertSame(['critical', 'critical', 'warning', 'warning', 'warning', 'warning'], array_column($all['troubles'], 'health'));
        $this->assertSame($problem, collect($all['troubles'])->firstWhere('section', 'storages')['problems']);
        $this->assertSame(2, collect($all['troubles'])->firstWhere('section', 'backups')['problems'][0]['replace']['count']);
        // Every link opens its page; the node page asks Proxmox for its guests.
        Http::fake(['*' => Http::response(['data' => []])]);
        foreach ([...$all['troubles'], ...$all['sections'], ...$all['storages']] as $row) {
            $this->get($row['href'])->assertOk();
        }

        $one = $this->page('?node='.$this->pve2->uuid);
        $this->assertSame(['disks' => 1, 'pools' => 1, 'san' => 1], self::attention($one));
        $this->assertSame([], $one['storages']);
        $this->assertSame('pve2', $one['node']['name']);
        $other = Cluster::factory()->create();
        $this->assertSame(0, $this->page('?cluster='.$other->uuid)['trouble_count']);

        // What an offline node said last is old.
        $this->storage($this->pve2, 'old', 95, more: ['health' => StorageHealth::Critical, 'health_problems' => $problem]);
        $this->pve2->forceFill(['status' => NodeStatus::Offline])->save();
        $old = collect($this->page()['storages'])->firstWhere('name', 'old');
        $this->assertSame([false, 'unknown', []], [$old['current'], $old['health'], $old['health_problems']]);
        $this->assertSame(['san' => 1, 'ceph' => 1, 'backups' => 1], self::attention($this->page()));

        // A cluster that stops answering leaves its nodes online in the database.
        $this->cluster->forceFill(['last_sync_error' => 'Could not reach Proxmox.'])->save();
        $lost = $this->page();
        $this->assertSame(['backups' => 1], self::attention($lost));
        $this->assertSame(['unknown'], array_values(array_unique(array_column($lost['storages'], 'health'))));
    }

    public function test_it_shows_only_what_the_administrator_may_see(): void
    {
        $this->storage($this->pve1, 'mine', 10);
        $this->storage($this->pve2, 'theirs', 10);
        NodeDisk::query()->forceCreate(['node_id' => $this->pve2->id, 'devpath' => '/dev/sdb', 'health' => StorageHealth::Critical, 'is_present' => true]);
        $admin = User::factory()->withTwoFactor()->withPermissions([Permission::NodesView])->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $admin->id, 'scope_type' => AccessScope::NODE, 'scope_id' => $this->pve1->id, 'effect' => AccessScope::INCLUDE]);
        $this->actingAs($admin);

        $page = $this->page();
        $this->assertSame(['mine'], array_column($page['storages'], 'name'));
        $this->assertSame([], $page['troubles']);
        $this->assertNotContains('backups', array_column($page['sections'], 'key'), 'Backups belong to servers.');
        $this->get('/admin/storage?node='.$this->pve2->uuid)->assertNotFound();
        $this->actingAs(User::factory()->withTwoFactor()->withPermissions([Permission::ServersView])->create())->get('/admin/storage')->assertForbidden();
    }

    public function test_a_type_from_a_plugin_is_named_as_one(): void
    {
        $plugin = StorageCapabilities::of($this->storage($this->pve1, 'array', 10, more: ['type' => 'vendorsan']));
        $this->assertSame([true, 'no', 'no'], [$plugin['plugin'], $plugin['snapshots'], $plugin['linked_clones']]);
        $this->assertFalse(StorageCapabilities::of($this->storage($this->pve1, 'thin', 10))['plugin']);
    }

    public function test_a_shared_storage_outlives_the_node_its_history_was_kept_under(): void
    {
        $kept = $this->storage($this->pve1, 'ceph', 40, true, ['health' => StorageHealth::Critical, 'health_problems' => []]);
        $this->storage($this->pve2, 'ceph', 40, true);
        foreach (range(0, 20) as $day) {
            $this->sample($kept, $day, 40 - $day);
        }
        // Its reading is as old as the node is away.
        $this->pve1->forceFill(['status' => NodeStatus::Offline])->save();
        $page = $this->page();
        $this->assertSame('ok', $page['storages'][0]['health']);
        $this->assertSame([], array_filter($page['troubles'], fn (array $trouble): bool => $trouble['name'] === 'ceph'));

        $this->pve1->delete();
        CapacityForecasts::forget();
        $page = $this->page();
        $this->assertCount(21, $page['history']);
        $this->assertSame('growing', $page['storages'][0]['forecast']);
    }
}
