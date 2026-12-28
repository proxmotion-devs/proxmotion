<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Domain\Search\PageSearch;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\NetworkStorage;
use App\Models\Notice;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Notifications\AdminAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

class NetworkStoragesTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    private User $admin;

    private bool $offline = false;

    private bool $fail = false;

    /** @var list<array<string, mixed>> */
    private array $configs = [[
        'storage' => 'nas', 'type' => 'nfs', 'server' => 'NAS.example.com', 'export' => '/pve/',
        'content' => 'images,backup', 'options' => 'rw,nfsvers=4.2,password=private-option',
    ]];

    /** @var list<array<string, mixed>> */
    private array $resources = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['proxmotion.notifications.enabled' => true, 'proxmotion.notifications.recipients' => []]);
        Notification::fake();
        $this->admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
        foreach (['pve1', 'pve2'] as $node) {
            $this->resources[] = [
                'storage' => 'nas', 'node' => $node, 'plugintype' => 'nfs', 'content' => 'images,backup',
                'status' => 'available', 'disk' => 25, 'maxdisk' => 100,
            ];
        }
        $this->fakeProxmox([
            '*/api2/json/nodes' => fn () => Http::response(['data' => [
                ['node' => 'pve1', 'status' => $this->offline ? 'offline' : 'online'],
                ['node' => 'pve2', 'status' => 'online'],
            ]]),
            '*/api2/json/storage' => fn () => Http::response(['data' => $this->configs], $this->fail ? 403 : 200),
            '*/api2/json/cluster/resources?type=storage' => fn () => Http::response(['data' => $this->resources]),
        ]);
    }

    private function sync(): void
    {
        $this->travel(5)->minutes();
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function firstStorage(): Storage
    {
        return $this->cluster->nodes()->where('name', 'pve1')->sole()->storages()->where('name', 'nas')->sole();
    }

    public function test_existing_reads_only_and_no_credentials_even_in_logs(): void
    {
        $this->configs[] = [
            'storage' => 'vault', 'type' => 'cifs', 'server' => '192.0.2.10', 'share' => 'pve', 'subdir' => '/x',
            'domain' => 'private-domain', 'username' => 'private-user', 'password' => 'private-password',
            'options' => 'private-options', 'smbversion' => '3.11',
        ];
        $this->configs[] = ['storage' => 'bare', 'type' => 'nfs'];
        $log = [];
        Log::listen(function (MessageLogged $event) use (&$log): void {
            $log[] = [$event->message, $event->context];
        });
        DB::enableQueryLog();
        $this->sync();
        $this->sync();
        $response = $this->actingAs($this->admin)->get(route('admin.network-storages.index'));
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/network-storages/Index')->where('storages.total', 3)
            ->where('storages.data.0.nodes.0.state', 'unknown')
            ->where('storages.data.1.version', '4.2')->where('storages.data.2.target', 'pve/x')
            ->where('storages.data.2.version', '3.11')->missing('storages.data.2.username'));
        $this->assertStringNotContainsString('private-', (string) $response->getContent());
        $this->assertStringNotContainsString('private-', (string) json_encode($log));
        $this->assertStringNotContainsString('private-', (string) json_encode(DB::getQueryLog()));
        DB::disableQueryLog();
        foreach (['/json/storage', '/cluster/resources?type=storage'] as $path) {
            $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), $path)));
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/scan/'));
    }

    public function test_the_second_failure_warns_once_and_recovery_ends_the_notice(): void
    {
        $this->sync();
        $storage = $this->firstStorage();
        $limited = $this->limited($this->cluster);
        $storage->update(['use_for_servers' => true]);
        $this->resources[0]['status'] = 'unavailable';
        $this->resources[0]['maxdisk'] = 0;
        $this->sync();
        $since = $storage->refresh()->unavailable_since;
        $this->assertNotNull($since);
        $this->assertFalse($storage->is_available);
        $this->assertSame(100, $storage->total_bytes);
        $this->assertSame(0, $storage->health->rank());
        Notification::assertNothingSent();

        $this->sync();
        $this->assertSame(StorageHealth::Warning, $storage->refresh()->health);
        $this->assertEquals($since, $storage->unavailable_since);
        $this->assertSame('The node cannot reach this network storage.', $storage->health_problems[0]['message']);
        $notice = Notice::query()->where('event', NotificationEvent::StorageUnhealthy)->sole();
        $this->sync();
        $this->assertSame('warning', $notice->severity);
        $this->assertNull($notice->refresh()->resolved_at);
        Notification::assertNotSentTo($limited, AdminAlert::class);
        Notification::assertSentToTimes($this->admin, AdminAlert::class, 1);
        $this->actingAs($this->admin)->get(route('admin.network-storages.index', ['state' => 'attention']))
            ->assertInertia(fn (Assert $page) => $page->where('counts.attention', 1)->where('summary.unreachable', 1)
                ->where('storages.data.0.nodes.0.state', 'unreachable')->where('storages.data.0.nodes.1.state', 'reachable')
                ->where('summary.total_bytes', 100)->where('storages.data.0.health', 'warning')
                ->where('alerts', fn ($alerts) => collect($alerts)->firstWhere('key', 'storage')['count'] === 1));

        $this->resources[0]['status'] = 'available';
        $this->sync();
        $this->assertNull($storage->refresh()->unavailable_since);
        $this->assertNotNull($notice->refresh()->resolved_at);
    }

    public function test_offline_and_failed_config_reads_keep_state_and_restrictions_clear_it(): void
    {
        $this->resources[0]['status'] = 'unavailable';
        $this->sync();
        $storage = $this->firstStorage();
        $since = $storage->unavailable_since;
        $storage->update(['use_for_backups' => true]);
        $this->offline = true;
        $this->sync();
        $this->assertEquals($since, $storage->refresh()->unavailable_since);
        $this->actingAs($this->admin)->get(route('admin.network-storages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.unreachable', 0)->where('storages.data.0.nodes.0.state', 'offline'));
        $this->offline = false;
        $this->fail = true;
        $this->sync();
        Notification::assertNothingSent();
        $this->assertTrue(NetworkStorage::query()->sole()->is_present);
        $this->fail = false;
        $this->sync();
        $this->assertSame(StorageHealth::Critical, $storage->refresh()->health);

        $this->configs[0]['nodes'] = 'pve2';
        $this->sync();
        $this->assertNull($storage->refresh()->unavailable_since);
        $this->assertSame(0, $storage->health->rank());
        $this->get(route('admin.network-storages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('storages.data.0.nodes.0.state', 'restricted')->where('counts.attention', 0));

        unset($this->configs[0]['nodes']);
        $this->sync();
        $this->assertNotNull($storage->refresh()->unavailable_since);
        $this->configs[0]['disable'] = '1';
        $this->sync();
        $this->assertNull($storage->refresh()->unavailable_since);
        $this->get(route('admin.network-storages.index', ['state' => 'disabled']))->assertInertia(fn (Assert $page) => $page
            ->where('counts.disabled', 1)->where('summary.total_bytes', 0)->where('storages.total', 1));
    }

    public function test_server_disks_are_critical_and_all_nodes_share_one_message(): void
    {
        $this->resources[0]['status'] = $this->resources[1]['status'] = 'unavailable';
        $this->sync();
        $limited = $this->limited($this->cluster);
        $storage = $this->firstStorage();
        $server = Server::factory()->create(['node_id' => $storage->node_id, 'storage_id' => $storage->id]);
        (new Backup)->forceFill([
            'server_id' => $server->id, 'cluster_id' => $server->cluster_id, 'node_id' => $server->node_id,
            'storage' => 'nas', 'volume' => 'nas:backup/x', 'kind' => 'manual',
            'vmid' => $server->vmid, 'hostname' => $server->hostname, 'disk_mib' => 1024,
        ])->save();
        $this->sync();
        $this->assertSame(StorageHealth::Critical, $storage->refresh()->health);
        $this->assertSame('critical', Notice::query()->where('event', NotificationEvent::StorageUnhealthy)->sole()->severity);
        Notification::assertSentTo($this->admin, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::StorageUnhealthy
            && count($alert->lines) === 2 && $alert->lines[1][1]['count'] === 2 && $alert->lines[1][1]['storage'] === 'nas');
        Notification::assertSentTo($limited, AdminAlert::class, fn (AdminAlert $alert) => $alert->event === NotificationEvent::StorageUnhealthy
            && $alert->lines[1][1]['count'] === 1 && ! isset($alert->lines[1][1]['network_nodes']));
        $this->actingAs($limited)->get(route('admin.network-storages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('storages.data.0.servers', 0)->where('storages.data.0.backups', 0)->where('storages.data.0.health', 'warning'));
        $this->actingAs($this->admin)->get(route('admin.network-storages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('storages.data.0.servers', 1)->where('storages.data.0.backups', 1)
            ->where('storages.data.0.server_uuid', $server->uuid)->where('storages.data.0.backup_server_uuid', $server->uuid)
            ->where('summary.total_bytes', 0)->where('summary.unreachable', 1));
    }

    public function test_aliases_across_clusters_use_the_latest_visible_size_even_with_filters(): void
    {
        $this->sync();
        $first = $this->cluster;
        $this->cluster = Cluster::factory()->create(['name' => 'dc2']);
        $this->configs[0]['storage'] = 'copy';
        $this->configs[0]['server'] = 'nas.example.com';
        $this->configs[0]['export'] = '/pve';
        $this->resources[0]['storage'] = 'copy';
        $this->resources[0]['maxdisk'] = 200;
        $this->resources[0]['disk'] = 50;
        array_pop($this->resources);
        $this->sync();
        $this->actingAs($this->admin)->get(route('admin.network-storages.index', [
            'cluster' => $first->uuid, 'type' => 'nfs', 'search' => '/PVE',
        ]))->assertInertia(fn (Assert $page) => $page->where('counts.all', 2)->where('storages.total', 1)
            ->where('summary.total_bytes', 200)->where('summary.used_bytes', 50)
            ->where('storages.data.0.aliases.0', 'dc2 / copy')->where('storages.data.0.total_bytes', 200));
        $this->get(route('admin.network-storages.index', ['search' => '%']))->assertInertia(fn (Assert $page) => $page->where('storages.total', 0));

        $limited = $this->limited($first);
        $this->actingAs($limited)->get(route('admin.network-storages.index'))->assertInertia(fn (Assert $page) => $page
            ->has('clusters', 1)->has('storages.data.0.nodes', 1)->has('storages.data.0.aliases', 0)
            ->where('counts.all', 1)->where('summary.total_bytes', 100));
    }

    public function test_a_transient_loss_resets_and_a_returning_definition_keeps_its_identity(): void
    {
        $this->resources[0]['status'] = 'unavailable';
        $this->sync();
        $share = NetworkStorage::query()->sole();
        $this->resources[0]['status'] = 'available';
        $this->sync();
        $this->assertNull($this->firstStorage()->unavailable_since);
        $this->resources[0]['status'] = 'unavailable';
        $this->sync();
        $configs = $this->configs;
        $this->configs = [];
        $this->fail = true;
        $this->sync();
        $this->assertTrue($share->refresh()->is_present);
        $this->fail = false;
        $this->sync();
        $this->assertFalse($share->refresh()->is_present);
        $this->configs = $configs;
        $this->sync();
        $this->assertTrue($share->refresh()->is_present);
        $this->assertNull($share->missing_since);
        Notification::assertNothingSent();
    }

    public function test_filtering_and_pagination_do_not_change_totals(): void
    {
        foreach (range(1, 26) as $number) {
            $this->configs[] = ['storage' => 'vault'.$number, 'type' => 'cifs', 'server' => 'files.example.com'];
        }
        $this->sync();
        $this->actingAs($this->admin)->get(route('admin.network-storages.index', [
            'search' => 'FILES', 'type' => 'cifs', 'page' => 2,
        ]))->assertInertia(fn (Assert $page) => $page->where('counts.all', 27)->where('summary.total_bytes', 100)
            ->where('storages.total', 26)->has('storages.data', 1)->where('filters.type', 'cifs'));
        $this->get(route('admin.network-storages.index', ['type' => 'dir']))->assertSessionHasErrors('type');
    }

    private function limited(Cluster $cluster): User
    {
        $user = User::factory()->withPermissions([Permission::NodesView, Permission::NodesManage])->withTwoFactor()->create(['scope_all' => false]);
        DB::table('user_scopes')->insert([
            'user_id' => $user->id, 'scope_type' => 'node', 'scope_id' => $cluster->nodes()->where('name', 'pve2')->sole()->id, 'effect' => 'include',
        ]);

        return $user;
    }

    public function test_permission_scope_missing_and_guarded_forget(): void
    {
        $this->configs[0]['nodes'] = 'pve1';
        $this->sync();
        $share = NetworkStorage::query()->sole();
        $index = route('admin.network-storages.index');
        $delete = route('admin.network-storages.destroy', $share);
        $this->actingAs($this->admin)->delete($delete)->assertStatus(409);
        $this->configs = $this->resources = [];
        $this->sync();
        $this->assertNotNull($share->refresh()->missing_since);
        $this->get($index.'?state=missing')->assertInertia(fn (Assert $page) => $page->where('counts.missing', 1)->where('storages.total', 1));
        $denied = User::factory()->withoutRole()->withTwoFactor()->create();
        $this->actingAs($denied)->get($index)->assertForbidden();
        $this->assertSame([], app(PageSearch::class)->find($denied, 'Network storage'));
        $viewer = User::factory()->withPermissions([Permission::NodesView])->withTwoFactor()->create();
        $this->actingAs($viewer)->delete($delete)->assertForbidden();
        $this->actingAs($this->limited($this->cluster))->get($index)->assertInertia(fn (Assert $page) => $page->where('counts.all', 0));
        $this->delete($delete)->assertNotFound();
        $this->actingAs($this->admin)->delete($delete)->assertRedirect();
        $this->assertModelMissing($share);
        $this->assertDatabaseHas('audit_logs', ['action' => 'network_storage.forgotten', 'subject_id' => $this->cluster->id]);
    }
}
