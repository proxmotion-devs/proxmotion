<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Infrastructure\StorageHealthCollector;
use App\Domain\Search\PageSearch;
use App\Enums\NodePoolKind;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodePool;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

class NodePoolsTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    /** @var list<array<string, mixed>> */
    private array $groups = [[
        'children' => [['free' => 0, 'leaf' => 1, 'name' => '/dev/sda3', 'size' => 536329846784]],
        'free' => 0, 'leaf' => 0, 'lvcount' => 6, 'name' => 'pve', 'size' => 536329846784,
    ]];

    /** @var list<array<string, mixed>> */
    private array $thin = [[
        'ctime' => '1782208462', 'lv' => 'data', 'lv_size' => 473918603264, 'lv_state' => 'a', 'lv_type' => 't',
        'metadata_size' => 1073741824, 'metadata_used' => 25447681, 'used' => 26302482481, 'vg' => 'pve',
    ]];

    /** @var list<array<string, string>>|null */
    private ?array $directories = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $zfs = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $details = [];

    /** @var list<array<string, string>>|null */
    private ?array $configs = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->fakeProxmox([
            '*/api2/json/storage' => fn () => $this->configs === null ? $this->proxmoxFixture('storage') : Http::response(['data' => $this->configs]),
            '*/api2/json/nodes/*/disks/zfs' => fn () => Http::response(['data' => $this->zfs]),
            '*/api2/json/nodes/*/disks/zfs/*' => function ($request) {
                $data = $this->details[basename($request->url())] ?? null;

                return Http::response(['data' => $data], $data === null ? 500 : 200);
            },
            '*/api2/json/nodes/*/disks/list' => Http::response(['data' => [
                ['devpath' => '/dev/sda', 'used' => 'LVM'],
                ['devpath' => '/dev/sdb', 'used' => '', 'model' => 'Example SSD', 'serial' => 'EX-2', 'size' => '123456'],
            ]]),
            '*/api2/json/nodes/*/disks/lvm' => fn () => Http::response(['data' => ['leaf' => 0, 'children' => $this->groups]]),
            '*/api2/json/nodes/*/disks/lvmthin' => fn () => Http::response(['data' => $this->thin]),
            '*/api2/json/nodes/*/disks/directory' => fn () => Http::response(['data' => $this->directories], $this->directories === null ? 500 : 200),
        ]);
    }

    private function sync(): void
    {
        $this->travel(StorageHealthCollector::diskIntervalMinutes() + 1)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function node(): Node
    {
        return $this->cluster->nodes()->where('name', 'pve1')->sole();
    }

    private function pool(string $name): NodePool
    {
        return $this->node()->pools()->where('name', $name)->sole();
    }

    public function test_one_reading_serves_the_layout_the_storages_and_the_pools(): void
    {
        $this->directories = [
            ['path' => '/var/lib', 'device' => '/dev/sdc', 'type' => 'xfs', 'options' => 'defaults', 'unitfile' => 'var-lib.mount'],
            ['path' => '/var', 'device' => '/dev/sdd'],
        ];
        $this->sync();
        $this->travel(5)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);

        // Thin pools at every sync, as their metadata can fill up quickly; the rest with the disks.
        foreach (['lvm' => 1, 'lvmthin' => 2, 'directory' => 1] as $path => $times) {
            $this->assertCount($times, Http::recorded(fn ($request) => str_ends_with($request->url(), "/nodes/pve1/disks/{$path}")));
        }
        $this->assertSame(4, NodePool::query()->count());
        $group = $this->pool('pve');
        $this->assertSame(NodePoolKind::Lvm, $group->kind);
        $this->assertSame(536329846784, $group->used_bytes);
        $this->assertSame(6, $group->details['volumes']);
        $this->assertSame(StorageHealth::Ok, $group->health);
        $this->assertSame(['local-lvm'], $group->storages);

        $thin = $this->pool('data');
        $this->assertSame('pve', $thin->volume_group);
        $this->assertSame(473918603264, $thin->size_bytes);
        $this->assertSame(26302482481, $thin->used_bytes);
        $this->assertSame(1073741824, $thin->metadata_size_bytes);
        $this->assertSame(25447681, $thin->metadata_used_bytes);
        $this->assertSame(['/dev/sda3'], $thin->devices);
        $this->assertSame(['local-lvm'], $thin->storages);
        $storage = $this->node()->storages()->where('name', 'local-lvm')->sole();
        $this->assertSame(['/dev/sda'], $storage->disk_devpaths);
        $this->assertSame($thin->metadata_used_bytes, $storage->metadata_used_bytes);

        $directory = $this->pool('/var/lib');
        $this->assertSame('xfs', $directory->details['filesystem']);
        $this->assertSame(['local'], $directory->storages);
        $this->assertNull($directory->used_bytes);
        $this->assertSame([], $this->pool('/var')->storages);
    }

    public function test_zfs_reuses_details_for_layout_and_keeps_the_last_tree_when_one_read_fails(): void
    {
        $this->configs = [
            ['storage' => 'local-lvm', 'type' => 'zfspool', 'pool' => 'tank/data/vms'],
            ['storage' => 'ceph-vm', 'type' => 'zfspool', 'pool' => 'tank2'],
            ['storage' => 'local', 'type' => 'dir', 'path' => '/var/lib/vz'],
        ];
        $this->zfs = [
            ['name' => 'tank', 'health' => 'ONLINE', 'size' => 100, 'alloc' => 15, 'frag' => 0, 'dedup' => 1.2],
            ['name' => 'tank2', 'health' => 'ONLINE', 'size' => 200, 'alloc' => 50],
        ];
        $this->details['tank'] = [
            'children' => [['name' => 'tank', 'children' => [['name' => '/dev/sda3', 'leaf' => 1, 'read' => '1']]]],
            'errors' => 'No known data errors', 'scan' => "scrub in progress since yesterday\n50% done",
        ];
        $this->details['tank2'] = ['children' => [['name' => '/dev/sda', 'leaf' => 1]]];
        $this->sync();
        $tank = $this->pool('tank');
        $this->assertSame(NodePoolKind::Zfs, $tank->kind);
        $this->assertSame(['local-lvm'], $tank->storages);
        $this->assertSame(['local-lvm' => 'tank/data/vms'], $tank->details['datasets']);
        $this->assertSame(['ceph-vm'], $this->pool('tank2')->storages);
        $this->assertSame(0, $tank->details['frag']);
        $this->assertSame(1.2, $tank->details['dedup']);
        $this->assertSame(StorageHealth::Warning, $tank->health);
        $this->assertSame(['count' => 1, 'device' => '/dev/sda3'], $tank->health_problems[0]['replace']);
        $this->assertSame(['/dev/sda'], $this->node()->storages()->where('name', 'local-lvm')->sole()->disk_devpaths);

        $this->zfs[0]['alloc'] = 99;
        app(ClusterSynchronizer::class)->sync($this->cluster);
        $this->assertSame(StorageHealth::Critical, $tank->refresh()->health);
        $this->directories = [['path' => '/var/lib', 'device' => 'tank/files', 'type' => 'zfs']];
        $this->zfs[0]['alloc'] = 20;
        $this->zfs[0]['frag'] = 3;
        $this->details['tank'] = null;
        $this->details['tank2'] = ['children' => [['name' => '/dev/sdb', 'leaf' => 1]], 'errors' => '2 data errors'];
        $this->sync();

        foreach (['zfs' => 3, 'zfs/tank' => 2, 'zfs/tank2' => 2] as $path => $times) {
            $this->assertCount($times, Http::recorded(fn ($request) => str_ends_with($request->url(), "/nodes/pve1/disks/{$path}")));
        }
        $this->assertSame(20, $tank->refresh()->used_bytes);
        $this->assertSame(3, $tank->details['frag']);
        $this->assertTrue($tank->details['stale']);
        $this->assertSame('/dev/sda3', $tank->details['vdevs'][1]['name']);
        $this->assertSame("scrub in progress since yesterday\n50% done", $tank->details['scan']);
        $this->assertSame(['local', 'local-lvm'], $tank->storages);
        $this->assertSame(StorageHealth::Warning, $tank->health);
        $this->assertSame(['/dev/sda'], $this->node()->storages()->where('name', 'local-lvm')->sole()->disk_devpaths);
        $this->assertSame(['/dev/sdb'], $this->node()->storages()->where('name', 'ceph-vm')->sole()->disk_devpaths);
        $this->assertSame(StorageHealth::Critical, $this->pool('tank2')->health);

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get(route('admin.node-pools.index', ['kind' => 'zfs', 'search' => '/dev/sda3']))
            ->assertInertia(fn (Assert $page) => $page->where('pools.total', 1)
                ->where('pools.data.0.details.vdevs.1.read', 1)->where('pools.data.0.details.datasets.local-lvm', 'tank/data/vms'));
    }

    public function test_zfs_state_uses_storage_rules_and_only_the_storage_mails(): void
    {
        $admin = User::factory()->create(['locale' => 'en']);
        $this->configs = [['storage' => 'local-lvm', 'type' => 'zfspool', 'pool' => 'tank']];
        $this->zfs = [['name' => 'tank', 'health' => 'ONLINE']];
        $this->details['tank'] = ['children' => [], 'errors' => 'Permanent errors have been detected in the following files:'];
        $this->sync();
        $this->assertSame(StorageHealth::Critical, $this->pool('tank')->health);
        Notification::assertNothingSent();

        $this->details['tank'] = ['children' => [], 'errors' => 'No known data errors'];
        $this->zfs[0]['health'] = 'DEGRADED';
        $this->sync();
        $this->assertSame(StorageHealth::Warning, $this->pool('tank')->health);
        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
        $this->zfs[0]['health'] = 'FAULTED';
        $this->sync();
        $this->assertSame(StorageHealth::Critical, $this->pool('tank')->health);

        $this->zfs = null;
        $this->sync();
        $this->assertTrue($this->pool('tank')->is_present);
        $this->zfs = [];
        $this->sync();
        $this->assertFalse($this->pool('tank')->is_present);
    }

    public function test_only_a_known_old_completed_scrub_warns(): void
    {
        $this->zfs = [['name' => 'tank', 'health' => 'ONLINE']];
        $old = now()->subDays(36)->format('D M d H:i:s Y');
        $recent = now()->subDays(34)->format('D M d H:i:s Y');
        $finished = 'scrub repaired 0B in 00:00:01 with 0 errors on ';
        foreach ([
            'none requested', "scrub in progress since {$old}", "resilvered 1G on {$old}",
            $finished.'some time ago', $finished.'Sun Feb 31 12:00:00 2020', $finished.$recent,
        ] as $scan) {
            $this->details['tank'] = ['children' => [], 'scan' => $scan];
            $this->sync();
            $this->assertSame(StorageHealth::Ok, $this->pool('tank')->health, $scan);
        }

        $this->details['tank']['scan'] = $finished.$old;
        $this->sync();
        $this->assertSame(StorageHealth::Warning, $this->pool('tank')->health);
    }

    public function test_a_failed_or_incomplete_reading_never_marks_pools_missing(): void
    {
        $this->sync();
        $this->assertFalse(AuditLog::query()->where('action', 'like', 'node_pool.%')->exists());
        $pool = $this->pool('data');
        $original = $this->thin;
        $this->thin = [];
        $this->directories = null;
        $this->sync();
        $this->assertTrue($pool->refresh()->is_present);

        $this->directories = [];
        $this->thin = [['vg' => 'pve']];
        $this->sync();
        $this->assertTrue($pool->refresh()->is_present);

        $this->thin = [];
        $this->sync();
        $this->assertFalse($pool->refresh()->is_present);
        $since = $pool->missing_since;
        $this->assertNotNull($since);
        $this->sync();
        $this->assertTrue($since->equalTo($pool->refresh()->missing_since));
        $this->assertSame(1, AuditLog::query()->where('action', 'node_pool.missing')->count());

        $this->thin = $original;
        $this->sync();
        $this->assertTrue($pool->refresh()->is_present);
        $this->assertNull($pool->missing_since);
        $this->assertSame(1, AuditLog::query()->where('action', 'node_pool.appeared')->where('properties->name', 'data')->count());
    }

    public function test_an_empty_first_reading_counts_and_thin_names_are_local_to_a_group(): void
    {
        $this->groups = $this->thin = [];
        $this->sync();
        $this->thin = [['lv' => 'data', 'vg' => 'pve'], ['lv' => 'data', 'vg' => 'extra']];
        $this->sync();
        $this->sync();
        $this->assertSame(2, NodePool::query()->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'node_pool.appeared')->count());
        $this->assertSame([], NodePool::query()->where('volume_group', 'extra')->sole()->storages);
    }

    public function test_only_the_storage_sends_mail(): void
    {
        $admin = User::factory()->create(['locale' => 'en']);
        $this->sync();
        $this->thin[0]['lv_state'] = '-';
        $this->sync();
        $this->assertSame(StorageHealth::Warning, $this->pool('data')->health);
        $this->thin[0]['lv_state'] = 'a';
        $this->thin[0]['used'] = '473918603264';
        $this->sync();
        $this->assertSame(StorageHealth::Critical, $this->pool('data')->health);
        Notification::assertNothingSent();

        $this->node()->storages()->where('name', 'local-lvm')->update(['use_for_servers' => true]);
        $this->thin[0]['used'] = 0;
        $this->thin[0]['metadata_used'] = 1073741824;
        $this->sync();
        $this->assertSame(':percent% of its thin pool metadata is used.', $this->pool('data')->health_problems[0]['message']);
        Notification::assertSentToTimes($admin, AdminAlert::class, 1);
    }

    public function test_filters_counts_and_disk_choices(): void
    {
        $this->directories = [['path' => '/mnt/free']];
        $this->sync();
        $admin = User::factory()->withTwoFactor()->create();
        $this->actingAs($admin)->get(route('admin.node-pools.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/pools/Index')->where('pools.total', 3)->where('counts.unused', 1)
            ->has('nodes.0.disks', 1)->where('nodes.0.disks.0.serial', 'EX-2')->where('nodes.0.disks.0.size_bytes', 123456));

        foreach ([['kind' => 'directory'], ['state' => 'unused'], ['search' => '/dev/sda3', 'kind' => 'lvmthin'], ['search' => 'data', 'cluster' => $this->cluster->uuid], ['kind' => 'lvm', 'node' => $this->node()->uuid]] as $query) {
            $this->get(route('admin.node-pools.index', $query))->assertInertia(fn (Assert $page) => $page->where('pools.total', 1));
        }
        $this->get(route('admin.node-pools.index', ['search' => '%']))->assertInertia(fn (Assert $page) => $page->where('pools.total', 0));
        $this->get(route('admin.node-pools.index', ['kind' => 'bad']))->assertSessionHasErrors('kind');
    }

    public function test_pagination_keeps_the_filter(): void
    {
        foreach (range(1, 26) as $number) {
            $this->directories[] = ['path' => '/mnt/dir'.$number];
        }
        $this->sync();

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get(route('admin.node-pools.index', ['kind' => 'directory', 'page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->where('pools.total', 26)->where('pools.current_page', 2)
                ->has('pools.data', 1)->where('filters.kind', 'directory'));
    }

    public function test_scope_permissions_and_forgetting_only_a_missing_pool(): void
    {
        $this->sync();
        $pool = $this->pool('data');
        $index = route('admin.node-pools.index');
        $delete = route('admin.node-pools.destroy', $pool);
        $admin = User::factory()->withTwoFactor()->create();
        $this->actingAs($admin)->delete($delete)->assertStatus(409);
        $this->thin = [];
        $this->sync();

        $denied = User::factory()->withoutRole()->withTwoFactor()->create();
        $this->actingAs($denied)->get($index)->assertForbidden();
        $search = app(PageSearch::class);
        $this->assertSame([], $search->find($denied, 'Storage pools'));
        $viewer = User::factory()->withPermissions([Permission::NodesView])->withTwoFactor()->create();
        $this->assertSame('node-pools', $search->find($viewer, 'Storage pools')[0]['key']);
        $this->actingAs($viewer)->get($index.'?state=attention')->assertInertia(fn (Assert $page) => $page
            ->where('counts.missing', 1)->where('pools.total', 1)->where('pools.data.0.name', 'data'));
        $this->delete($delete)->assertForbidden();

        $limited = User::factory()->withPermissions([Permission::NodesView, Permission::NodesManage])->withTwoFactor()->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $limited->id, 'scope_type' => 'node', 'scope_id' => $this->cluster->nodes()->where('name', 'pve2')->sole()->id, 'effect' => 'include']);
        $this->actingAs($limited)->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('counts.all', 0)->where('pools.total', 0)->has('nodes', 1)->has('nodes.0.disks', 0));
        $this->get($index.'?node='.$this->node()->uuid)->assertNotFound();
        $this->delete($delete)->assertNotFound();

        $this->actingAs($admin)->delete($delete)->assertRedirect();
        $this->assertModelMissing($pool);
        $this->assertDatabaseHas('audit_logs', ['action' => 'node_pool.forgotten', 'subject_id' => $this->node()->id]);
    }
}
