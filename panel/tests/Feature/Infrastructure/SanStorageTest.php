<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Access\AccessScope;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Infrastructure\SanInventory;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Notice;
use App\Models\SanLun;
use App\Models\SanSession;
use App\Models\User;
use App\Notifications\AdminAlert;
use App\Proxmox\Data\SanLunInfo;
use App\Proxmox\Data\SanSessionInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

class SanStorageTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private const string WWID = '3600140579819432b7484e38b3e06773e';

    private Cluster $cluster;

    private User $admin;

    private string $version = '9.3.1';

    private bool $fail = false;

    /** @var array<string, list<array<string, mixed>>> */
    private array $luns = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        $this->luns = ['pve1' => [self::lun()], 'pve2' => [self::lun()]];

        $status = json_decode((string) file_get_contents(base_path('tests/Fixtures/proxmox/node-status.json')), true);
        $this->fakeProxmox([
            '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve1', 'status' => 'online'], ['node' => 'pve2', 'status' => 'online']]]),
            '*/api2/json/nodes/*/status' => fn () => Http::response(['data' => [...$status['data'], 'pveversion' => "pve-manager/{$this->version}/abc"]]),
            '*/api2/json/storage' => Http::response(['data' => [
                ['storage' => 'san1', 'type' => 'iscsi', 'target' => 'iqn.2003-01.org.example.san:one', 'portal' => '192.0.2.2', 'content' => 'none', 'shared' => 1],
                ['storage' => 'san1-lvm', 'type' => 'lvm', 'vgname' => 'sanvg', 'content' => 'images', 'shared' => 1],
            ]]),
            '*/api2/json/nodes/*/san/luns' => fn (Request $request) => $this->answer($this->luns[self::node($request)]),
            '*/api2/json/nodes/*/san/iscsi/target' => fn (Request $request) => $this->answer($this->sessions[self::node($request)] ?? []),
        ]);
    }

    private static function node(Request $request): string
    {
        return str_contains($request->url(), '/nodes/pve1/') ? 'pve1' : 'pve2';
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function answer(array $rows): mixed
    {
        return Http::response(['data' => $rows], $this->fail ? 501 : 200);
    }

    /**
     * As Proxmox VE 9.3.1 answers for a LUN with managed multipath and LVM on it.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function lun(array $changes = []): array
    {
        return array_filter([...[
            'by-id' => '/dev/disk/by-id/dm-uuid-mpath-'.self::WWID, 'devpath' => '/dev/mapper/'.self::WWID,
            'iscsi-lun' => 0, 'iscsi-target' => 'iqn.2003-01.org.example.san:one', 'model' => 'lun-a', 'vendor' => 'LIO-ORG',
            'multipath' => 'storage', 'multipath-storage' => 'san1',
            'path-list' => [
                ['address' => '198.51.100.2:3260', 'checker-state' => 'ready', 'device' => '/dev/sdb', 'state' => 'active'],
                ['address' => '192.0.2.2:3260', 'checker-state' => 'ready', 'device' => '/dev/sdc', 'state' => 'active'],
            ],
            'paths-active' => 2, 'paths-expected' => 2, 'paths-total' => 2, 'size' => 2147483648, 'state' => 'optimal',
            'transport' => 'iscsi', 'usage' => 'lvm', 'used-by-storage' => 'san1-lvm', 'vgname' => 'sanvg', 'wwid' => self::WWID,
        ], ...$changes], fn (mixed $value): bool => $value !== null);
    }

    private function sync(): void
    {
        $this->travel(5)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function row(string $node = 'pve1'): SanLun
    {
        return SanLun::query()->whereRelation('node', 'name', $node)->sole();
    }

    private function limited(Node $node): User
    {
        $user = User::factory()->withPermissions([Permission::NodesView, Permission::NodesManage])->withTwoFactor()->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => 'node', 'scope_id' => $node->id, 'effect' => 'include']);

        return $user;
    }

    /**
     * @param  array<string, string>  $query
     * @return TestResponse<Response>
     */
    private function page(array $query = []): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.san.index', $query))->assertOk();
    }

    public function test_a_lun_of_two_nodes_is_listed_once_with_both(): void
    {
        $this->sessions['pve1'] = [
            ['target' => 'iqn.2003-01.org.example.san:one', 'portal' => '192.0.2.2:3260', 'session-id' => 2, 'state' => 'logged-in', 'used-by-storage' => 'san1', 'devices' => [['devpath' => '/dev/sdc', 'lun' => 0]]],
            ['target' => 'iqn.2003-01.org.example.san:one', 'portal' => '198.51.100.2:3260', 'state' => 'not-connected'],
        ];
        $this->sync();

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('admin/san/Index')->where('supported', true)
            ->where('luns.total', 1)->where('luns.data.0.wwid', self::WWID)
            ->where('luns.data.0.storages', ['san1-lvm'])->where('luns.data.0.health', 'ok')
            ->where('luns.data.0.nodes.0.name', 'pve1')->where('luns.data.0.nodes.1.name', 'pve2')
            ->where('luns.data.0.nodes.0.active', 2)->where('luns.data.0.nodes.0.state', 'read')
            ->where('luns.data.0.single_path', false)
            ->where('summary', ['single_path' => 0, 'size_bytes' => 2147483648])
            ->where('counts', ['all' => 1, 'attention' => 0, 'unused' => 0, 'missing' => 0])
            ->has('sessions', 2)->where('sessions.0.nodes.0.state', 'logged-in')->where('sessions.1.nodes.0.state', 'not-connected'));
        $this->page(['search' => 'SANVG'])->assertInertia(fn (Assert $page) => $page->where('luns.total', 1));
        $this->page(['state' => 'unused'])->assertInertia(fn (Assert $page) => $page->where('luns.total', 0));
        $this->page(['transport' => 'fc'])->assertInertia(fn (Assert $page) => $page->where('luns.total', 0));
        Notification::assertNothingSent();
        $this->assertFalse(Http::recorded(fn ($request) => str_contains($request->url(), '/san/') && $request->method() !== 'GET')->isNotEmpty());
    }

    public function test_older_nodes_are_not_asked(): void
    {
        $this->version = '9.2.9';
        $this->sync();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/san/'));
        $this->page()->assertInertia(fn (Assert $page) => $page->where('supported', false));

        foreach (['10.0.1' => true, '9.3.0' => true, '9.3~beta1' => true, '8.4.1' => false, '' => false] as $manager => $supported) {
            $this->assertSame($supported, SanInventory::supported((new Node)->forceFill(['system' => ['manager' => $manager]])), $manager);
        }
        $this->assertFalse(SanInventory::supported(new Node));
    }

    public function test_nodes_without_a_san_are_read_only_with_their_disks(): void
    {
        $this->luns = ['pve1' => [], 'pve2' => [self::lun()]];
        $this->sync();
        $this->sync();
        $count = fn (string $node) => Http::recorded(fn ($request) => str_contains($request->url(), "/nodes/{$node}/san/luns"))->count();
        // pve1 has a row, as the shared storage needs the LUN there.
        $this->assertSame([2, 2], [$count('pve1'), $count('pve2')]);

        $this->luns = ['pve1' => [], 'pve2' => []];
        SanLun::query()->delete();
        $this->sync();
        $this->sync();
        $this->assertLessThanOrEqual(3, $count('pve1'));
    }

    public function test_a_lost_path_warns_once_for_both_nodes_and_recovers(): void
    {
        $this->sync();
        $limited = $this->limited($this->cluster->nodes()->where('name', 'pve1')->sole());
        $degraded = self::lun(['state' => 'degraded', 'paths-active' => 1]);
        $this->luns = ['pve1' => [$degraded], 'pve2' => [$degraded]];
        $this->sync();
        $this->sync();

        $row = $this->row();
        $this->assertSame(StorageHealth::Warning, $row->health);
        $this->assertSame(['active' => 1, 'expected' => 2], $row->health_problems[0]['replace'] ?? null);
        $notice = Notice::query()->where('event', NotificationEvent::StorageUnhealthy)->sole();
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);
        $lines = (string) json_encode($notice->lines);
        $this->assertSame(1, substr_count($lines, 'LUN :lun (nodes: :count):'));
        $this->assertSame(1, substr_count($lines, ':active of :expected paths work.'));
        $shown = (string) json_encode($notice->alert('new', AccessScope::for($limited))->lines);
        $this->assertStringNotContainsString('network_nodes', $shown);
        $this->assertStringContainsString('"count":1', $shown);
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('alerts', fn ($alerts) => str_contains((string) json_encode($alerts), self::WWID)));

        $this->luns = ['pve1' => [self::lun()], 'pve2' => [self::lun()]];
        $this->sync();
        $this->assertSame(StorageHealth::Ok, $this->row()->health);
        $this->assertNotNull($notice->refresh()->resolved_at);
    }

    public function test_the_rules_for_paths(): void
    {
        $cases = [
            [['state' => 'failed', 'paths-active' => 0], 'critical', 'The node has no working path to this LUN.'],
            [['state' => null, 'paths-active' => 0], 'critical', 'The node has no working path to this LUN.'],
            [['state' => 'failed', 'usage' => 'unused', 'used-by-storage' => null, 'vgname' => null], 'warning', 'The node has no working path to this LUN.'],
            [['paths-expected' => null, 'paths-active' => 1], 'warning', ':active of :expected paths work.'],
            [['state' => 'degraded', 'paths-active' => null], 'warning', 'Proxmox reports this LUN as degraded.'],
            [['multipath' => 'pending'], 'warning', 'Its multipath map does not exist yet.'],
            [['multipath' => 'none'], 'warning', 'It has several paths but no multipath map, so a lost path stops it.'],
            [['multipath' => 'none', 'usage' => 'unused', 'used-by-storage' => null], 'ok', null],
            [['multipath' => 'none', 'paths-total' => 1, 'paths-active' => 1, 'paths-expected' => null], 'ok', null],
        ];

        foreach ($cases as [$changes, $health, $message]) {
            $this->luns['pve1'] = [self::lun($changes)];
            $this->sync();
            $row = $this->row();
            $this->assertSame($health, $row->health->value, (string) json_encode($changes));
            $this->assertSame($message, $row->health_problems[0]['message'] ?? null);
        }
        $this->page()->assertInertia(fn (Assert $page) => $page->where('luns.data.0.single_path', true)->where('summary.single_path', 1));
    }

    public function test_a_lun_without_paths_keeps_what_was_on_it(): void
    {
        $this->sync();
        $dark = self::lun(['state' => 'failed', 'paths-active' => 0, 'usage' => 'unused', 'used-by-storage' => null, 'vgname' => null]);
        $this->luns['pve1'] = [$dark];
        $this->sync();
        $row = $this->row();
        $this->assertSame([StorageHealth::Critical, 'san1-lvm', 'sanvg'], [$row->health, $row->storage, $row->volume_group]);
        $this->luns['pve1'] = [self::lun(['usage' => 'unused', 'used-by-storage' => null, 'vgname' => null])];
        $this->sync();
        $this->assertNull($this->row()->storage);
    }

    public function test_a_node_that_does_not_see_the_shared_lun_is_reported(): void
    {
        $this->luns['pve2'] = [];
        $this->sync();
        $missing = $this->row('pve2');
        $this->assertFalse($missing->is_present);
        $this->assertSame('san1-lvm', $missing->expected_by);
        $this->assertSame(StorageHealth::Warning, $missing->health);
        $this->assertSame(StorageHealth::Warning, $this->cluster->refresh()->storageHealth());
        $this->page()->assertInertia(fn (Assert $page) => $page->where('counts.missing', 1)
            ->where('luns.data.0.nodes.1.state', 'missing')->where('luns.data.0.nodes.1.forgettable', false));
        $this->actingAs($this->admin)->delete(route('admin.san.destroy', $missing))->assertStatus(409);

        $this->luns['pve2'] = [self::lun()];
        $this->sync();
        $this->assertTrue($this->row('pve2')->is_present);
        $this->assertSame(StorageHealth::Ok, $this->row('pve2')->health);
    }

    public function test_a_used_lun_that_disappears_stays_until_it_is_forgotten(): void
    {
        $own = self::lun(['wwid' => '3600b', 'vgname' => 'localvg', 'used-by-storage' => 'other']);
        $unused = self::lun(['wwid' => '3600c', 'usage' => 'unused', 'vgname' => null, 'used-by-storage' => null]);
        $this->luns = ['pve1' => [$own, $unused], 'pve2' => []];
        $this->sync();
        $this->assertSame(2, SanLun::query()->count());

        $this->fail = true;
        $this->sync();
        $this->assertSame(2, SanLun::query()->where('is_present', true)->count());

        $this->fail = false;
        $this->luns['pve1'] = [];
        $this->sync();
        $lun = SanLun::query()->sole();
        $this->assertSame('3600b', $lun->wwid);
        $this->assertSame('Proxmox no longer reports this LUN.', $lun->health_problems[0]['message'] ?? null);
        $this->assertSame(1, AuditLog::query()->where('action', 'san_lun.missing')->count());

        $this->actingAs($this->limited(Node::factory()->create()))->delete(route('admin.san.destroy', $lun))->assertNotFound();
        $this->actingAs($this->admin)->delete(route('admin.san.destroy', $lun))->assertRedirect();
        $this->assertSame(0, SanLun::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'san_lun.forgotten')->count());
    }

    public function test_only_nodes_in_scope_are_shown_and_counted(): void
    {
        $this->luns['pve2'] = [self::lun(['state' => 'failed', 'paths-active' => 0])];
        $this->sessions['pve2'] = [['target' => 'iqn.2003-01.org.example.san:private', 'portal' => '192.0.2.9:3260', 'state' => 'failed']];
        $this->sync();
        $limited = $this->limited($this->cluster->nodes()->where('name', 'pve1')->sole());

        $response = $this->actingAs($limited)->get(route('admin.san.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('luns.data.0.nodes', 1)->where('luns.data.0.health', 'ok')->where('counts.attention', 0)->has('sessions', 0));
        $this->assertStringNotContainsString('san:private', (string) $response->getContent());
    }

    public function test_the_process_that_uses_a_lun_is_never_kept(): void
    {
        $this->luns['pve1'] = [self::lun(['usage' => 'unused', 'used-by-storage' => null, 'detail' => 'private-detail', 'used-by-process' => 'private-process', 'used-by-guest' => 4711])];
        DB::enableQueryLog();
        $this->sync();
        $queries = (string) json_encode(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertStringNotContainsString('private-', $queries);
        $this->assertTrue($this->row()->in_use);
        $this->assertStringNotContainsString('private-', (string) $this->page()->getContent());
    }

    public function test_odd_answers(): void
    {
        $bare = SanLunInfo::fromArray(['wwid' => ' w ', 'devpath' => '/dev/sdb', 'usage' => 'new', 'multipath' => 'new', 'size' => '12', 'paths-active' => -1, 'iscsi-lun' => 4294967296, 'path-list' => ['x', ['state' => 5], ['device' => '/dev/sdb']]]);
        $this->assertSame(['w', 'unknown', 'unknown', false, 12, null], [$bare->wwid, $bare->usage, $bare->multipath, $bare->inUse, $bare->sizeBytes, $bare->active ?? $bare->unit]);
        $this->assertSame([['device' => '/dev/sdb']], $bare->paths);
        $this->assertSame('unknown', SanSessionInfo::fromArray(['target' => 't', 'portal' => 'p', 'state' => 'odd', 'devices' => 'x'])->state);
        $this->expectException(ProxmoxException::class);
        SanLunInfo::fromArray(['devpath' => '/dev/sdb']);
    }

    public function test_sessions_that_are_gone_are_removed(): void
    {
        $this->sessions['pve1'] = [
            ['target' => 't', 'portal' => 'p', 'state' => 'failed'], ['target' => 't', 'portal' => 'p', 'state' => 'logged-in'], ['target' => 't', 'portal' => 'p', 'state' => 'failed'],
        ];
        $this->sync();
        $this->assertSame('logged-in', SanSession::query()->sole()->state);
        $this->sessions['pve1'] = [];
        $this->sync();
        $this->assertSame(0, SanSession::query()->count());
    }
}
