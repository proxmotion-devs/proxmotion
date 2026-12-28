<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Models\CephCluster;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\User;
use App\Notifications\AdminAlert;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/**
 * The Ceph cluster Proxmox manages (docs/adr/0106), as Proxmox VE 9.3.1 with Ceph 20.2.5 answers.
 */
class CephTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    private User $admin;

    /** @var array<string, mixed> */
    private array $status;

    /** @var list<string> */
    private array $failing = [];

    /** @var list<array<string, mixed>> */
    private array $storages = [
        ['storage' => 'vms', 'type' => 'rbd', 'pool' => 'vm', 'content' => 'images', 'shared' => 1],
        ['storage' => 'files', 'type' => 'cephfs', 'content' => 'iso', 'shared' => 1],
        ['storage' => 'elsewhere', 'type' => 'rbd', 'pool' => 'vm', 'monhost' => '192.0.2.9', 'shared' => 1],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->status = self::ceph();

        $answer = fn (Closure|array $data) => function (Request $request) use ($data) {
            foreach ($this->failing as $part) {
                if (str_ends_with($request->url(), $part)) {
                    return Http::response(['data' => null, 'message' => 'got timeout'], 500);
                }
            }

            return Http::response(['data' => $data instanceof Closure ? $data() : $data]);
        };
        $osd = fn (int $id, string $host, array $changes = []): array => [...[
            'id' => (string) $id, 'type' => 'osd', 'name' => "osd.{$id}", 'host' => $host, 'status' => 'up', 'in' => 1, 'device_class' => 'ssd',
            'bytes_used' => 2896412672, 'total_space' => 64424509440, 'pgs' => 33, 'commit_latency_ms' => 1, 'ceph_version_short' => '20.2.5', 'blfsdev' => '/dev/dm-7',
        ], ...$changes];

        $this->fakeProxmox([
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online'], ['node' => 'pve2', 'status' => 'online']]]),
            '*/api2/json/storage' => $answer(fn () => $this->storages),
            '*/api2/json/cluster/ceph/status' => $answer(fn () => $this->status),
            '*/api2/json/cluster/ceph/flags' => $answer([['name' => 'noout', 'value' => 1], ['name' => 'noscrub', 'value' => 0]]),
            '*/api2/json/nodes/*/ceph/osd' => $answer(['flags' => 'sortbitwise', 'root' => ['leaf' => 0, 'children' => [
                ['id' => '-1', 'type' => 'root', 'name' => 'default', 'children' => [
                    ['id' => '-9', 'type' => 'rack', 'name' => 'r1', 'children' => [['id' => '-3', 'type' => 'host', 'name' => 'pve1', 'children' => [$osd(0, 'pve1')]]]],
                    ['id' => '-5', 'type' => 'host', 'name' => 'pve2', 'children' => [
                        array_diff_key($osd(1, 'pve2', ['status' => 'down', 'in' => 0]), ['bytes_used' => 1, 'total_space' => 1, 'commit_latency_ms' => 1]),
                    ]],
                ]],
            ]]]),
            '*/api2/json/nodes/*/ceph/pool' => $answer([
                ['pool_name' => 'vm', 'type' => 'replicated', 'size' => 3, 'min_size' => 2, 'pg_num' => 32, 'pg_num_final' => 64, 'pg_autoscale_mode' => 'on',
                    'crush_rule_name' => 'replicated_rule', 'bytes_used' => 4442827205, 'percent_used' => 0.0247699711471796, 'application_metadata' => ['rbd' => []]],
            ]),
            '*/api2/json/nodes/*/ceph/mon' => $answer([
                ['name' => 'pve1', 'host' => 'pve1', 'addr' => '192.0.2.1:6789/0', 'state' => 'running', 'quorum' => 1, 'ceph_version_short' => '20.2.5'],
                ['name' => 'pve2', 'host' => 'pve2', 'addr' => '192.0.2.2:6789/0', 'state' => 'stopped', 'ceph_version_short' => '19.2.3'],
            ]),
            '*/api2/json/nodes/*/ceph/mgr' => $answer([['name' => 'pve1', 'host' => 'pve1', 'state' => 'active']]),
            '*/api2/json/nodes/*/ceph/mds' => $answer([]),
            '*/api2/json/nodes/*/ceph/fs' => $answer([['name' => 'cephfs', 'metadata_pool' => 'cephfs_metadata', 'data_pool' => 'cephfs_data']]),
        ]);
    }

    /**
     * @param  array<string, string>  $checks
     * @return array<string, mixed>
     */
    private static function ceph(string $health = 'HEALTH_OK', array $checks = [], bool $manager = true, int $used = 5702123520): array
    {
        return [
            'fsid' => '00000000-0000-4000-8000-000000000001',
            'health' => ['status' => $health, 'checks' => array_map(fn (string $message) => [
                'severity' => 'HEALTH_WARN', 'muted' => false, 'summary' => ['message' => $message, 'count' => 1], 'detail' => [['message' => 'addr 192.0.2.77 is down']],
            ], $checks)],
            'quorum_names' => ['pve2'],
            'mgrmap' => ['available' => $manager, 'active_name' => $manager ? 'pve1' : '', 'available_modules' => [['name' => 'alerts']]],
            'osdmap' => ['num_osds' => 2, 'num_up_osds' => 1, 'num_in_osds' => 1],
            'pgmap' => ['bytes_total' => 128849018880, 'bytes_used' => $used, 'bytes_avail' => 123146895360, 'num_pgs' => 33, 'num_objects' => 655,
                'degraded_objects' => 655, 'degraded_ratio' => 0.333333333333333, 'pgs_by_state' => [['state_name' => 'active+undersized+degraded', 'count' => 33]]],
        ];
    }

    private function sync(): void
    {
        $this->travel(5)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
        $this->cluster->refresh();
    }

    public function test_the_page_shows_what_ceph_reports(): void
    {
        $this->status = self::ceph('HEALTH_WARN', ['OSD_DOWN' => '1 osds down']);
        $this->sync();

        // A node with a monitor in the quorum is asked.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/nodes/pve2/ceph/osd'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/nodes/pve1/ceph/osd'));
        $this->assertStringNotContainsString('192.0.2', (string) json_encode(CephCluster::query()->sole()->getAttributes()));

        $this->actingAs($this->admin)->get(route('admin.ceph.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/ceph/Index')
            ->has('clusters', 1)
            ->where('ceph.name', 'dc1')
            ->where('ceph.health', 'HEALTH_WARN')
            ->where('ceph.checks.0.message', '1 osds down')
            ->where('ceph.has_manager', true)
            ->where('ceph.complete', true)
            ->where('ceph.stale', false)
            ->where('ceph.flags', ['noout'])
            ->where('ceph.figures.osds_up', 1)
            ->where('ceph.figures.bytes_total', 128849018880)
            ->where('ceph.figures.degraded_objects', 655)
            ->where('ceph.figures.misplaced_objects', 0)
            ->where('ceph.figures.pg_states', [['name' => 'active+undersized+degraded', 'count' => 33]])
            ->has('ceph.osds', 2)
            ->where('ceph.osds.0.host', 'pve1')
            ->where('ceph.osds.0.up', true)
            ->where('ceph.osds.0.used_bytes', 2896412672)
            ->where('ceph.osds.1.up', false)
            ->where('ceph.osds.1.in', false)
            ->where('ceph.osds.1.total_bytes', null)
            ->where('ceph.pools.0.storages', ['vms'])
            ->where('ceph.pools.0.pgs_final', 64)
            ->where('ceph.pools.0.applications', ['rbd'])
            ->where('ceph.file_systems.0.storages', ['files'])
            ->where('ceph.daemons.1.quorum', false)
            ->where('ceph.versions', ['19.2.3', '20.2.5']));
    }

    public function test_without_a_manager_the_last_usage_stays_with_its_time(): void
    {
        $this->sync();
        $read = CephCluster::query()->sole()->usage_read_at;
        $this->status = self::ceph('HEALTH_WARN', ['MGR_DOWN' => 'no active mgr'], manager: false, used: 1);
        $this->sync();

        $ceph = CephCluster::query()->sole();
        $this->assertFalse($ceph->has_manager);
        $this->assertSame(5702123520, $ceph->figures['bytes_used']);
        $this->assertCount(2, $ceph->osds);
        $this->assertTrue($read?->equalTo($ceph->usage_read_at));
        $this->assertTrue($ceph->services_read_at?->gt($read));
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/ceph/osd')));
    }

    public function test_a_failed_reading_keeps_what_was_known(): void
    {
        $this->sync();
        $this->failing = ['/ceph/osd', '/ceph/mon'];
        $this->sync();
        $ceph = CephCluster::query()->sole();
        $this->assertCount(2, $ceph->osds);
        $this->assertCount(3, $ceph->daemons);
        $this->assertTrue($ceph->status_read_at?->gt($ceph->usage_read_at));

        $this->failing = ['/cluster/ceph/status'];
        for ($i = 0; $i < 4; $i++) {
            $this->sync();
        }
        $this->actingAs($this->admin)->get(route('admin.ceph.index'))->assertInertia(fn (Assert $page) => $page
            ->where('ceph.stale', true)->has('ceph.osds', 2));
    }

    public function test_every_new_check_is_reported_once_even_while_ceph_already_warns(): void
    {
        $this->sync();
        Notification::assertNothingSent();

        $told = fn (string $message) => Notification::sent($this->admin, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::StorageUnhealthy
            && in_array(['Ceph: :message', ['message' => $message]], $alert->lines, true))->count();

        $this->status = self::ceph('HEALTH_WARN', ['MON_DOWN' => '1/3 mons down']);
        $this->sync();
        $this->assertSame(1, $told('1/3 mons down'));

        // The count in the text changes: nothing new.
        $this->travel(2)->hours();
        $this->status = self::ceph('HEALTH_WARN', ['MON_DOWN' => '1/3 mons down, quorum pve2']);
        $this->sync();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);

        $this->status = self::ceph('HEALTH_WARN', ['MON_DOWN' => '1/3 mons down', 'OSD_DOWN' => '1 osds down']);
        $this->sync();
        $this->assertSame(1, $told('1 osds down'));
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 2);
    }

    public function test_ceph_is_forgotten_when_no_storage_uses_it(): void
    {
        $this->sync();
        $this->assertSame(1, CephCluster::query()->count());

        // The list of storages cannot be read: nothing is forgotten.
        $this->failing = ['/api2/json/storage'];
        $this->sync();
        $this->assertSame(1, CephCluster::query()->count());

        $this->failing = [];
        $this->storages = [$this->storages[2]];
        $this->sync();
        $this->assertSame(0, CephCluster::query()->count());
        $this->assertNull($this->cluster->ceph_health);
        $this->actingAs($this->admin)->get(route('admin.ceph.index'))->assertInertia(fn (Assert $page) => $page->where('ceph', null)->has('clusters', 0));
    }

    public function test_an_administrator_of_one_node_sees_only_its_osds_and_services(): void
    {
        $this->sync();
        $other = Cluster::factory()->create(['ceph_health' => 'HEALTH_ERR']);
        (new CephCluster)->forceFill(['cluster_id' => $other->id])->save();

        $user = User::factory()->withPermissions([Permission::NodesView])->withTwoFactor()->create(['scope_all' => false]);
        DB::table('user_scopes')->insert([
            'user_id' => $user->id, 'scope_type' => 'node', 'effect' => 'include',
            'scope_id' => Node::query()->where('cluster_id', $this->cluster->id)->where('name', 'pve1')->sole()->id,
        ]);

        $this->actingAs($user)->get(route('admin.ceph.index'))->assertInertia(fn (Assert $page) => $page
            ->has('clusters', 1)
            ->where('ceph.complete', false)
            ->has('ceph.osds', 1)->where('ceph.osds.0.host', 'pve1')
            ->has('ceph.daemons', 2));
        $this->get(route('admin.ceph.index', ['cluster' => $other->uuid]))->assertInertia(fn (Assert $page) => $page->where('ceph', null));

        // The worst cluster opens first, another one on request.
        $this->actingAs($this->admin)->get(route('admin.ceph.index'))->assertInertia(fn (Assert $page) => $page->has('clusters', 2)->where('ceph.uuid', $other->uuid));
        $this->get(route('admin.ceph.index', ['cluster' => $this->cluster->uuid]))->assertInertia(fn (Assert $page) => $page->where('ceph.name', 'dc1'));

        $none = User::factory()->withPermissions([Permission::ServersView])->withTwoFactor()->create();
        $this->actingAs($none)->get(route('admin.ceph.index'))->assertForbidden();
    }
}
