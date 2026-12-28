<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\Permission;
use App\Jobs\SyncCluster;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodePackageReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/** Pending updates of the nodes, listed only (docs/adr/0099). */
class NodeUpdatesTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->withTwoFactor()->create();
    }

    /** @param array<string, mixed> $values */
    private static function report(Node $node, array $values = []): void
    {
        (new NodePackageReport)->forceFill([
            'node_id' => $node->id, 'updates_count' => 0, 'installed' => [], 'updates' => [], 'repositories' => [], 'problems' => [], 'read_at' => now(), ...$values,
        ])->save();
    }

    public function test_the_sync_reads_the_updates_without_changing_the_node(): void
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        $report = $cluster->nodes()->where('name', 'pve1')->sole()->packageReport;
        $this->assertNotNull($report);
        $this->assertSame(3, $report->updates_count);
        $this->assertSame(['name' => 'proxmox-kernel-7.0.14-36-pve-signed', 'title' => 'Proxmox Kernel Image (signed)', 'from' => null, 'to' => '7.0.14-36', 'origin' => 'Proxmox'], $report->updates[1]);
        $this->assertSame(['proxmox-ve' => '9.3.0', 'pve-manager' => '9.3.1', 'proxmox-kernel-helper' => '9.2.3', 'proxmox-kernel-7.0' => '7.0.14-36', 'qemu-server' => '9.2.24'], $report->installed);
        $this->assertSame([true, true, false, true], array_column($report->repositories, 'is_enabled'));
        $this->assertSame(1798327599, $report->refreshed_at?->getTimestamp());
        $this->assertTrue($report->refresh_failed);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');

        // A second reading replaces the first.
        DB::table('nodes')->update(['system' => null]);
        app(ClusterSynchronizer::class)->sync($cluster);
        $this->assertSame(1, NodePackageReport::query()->whereBelongsTo($report->node)->count());
    }

    public function test_repository_warnings_are_kept_and_logins_are_not(): void
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/proxmox/node-apt-repositories.json')), true);
        $data['data']['files'][2]['repositories'][0]['URIs'] = ['https://user:secret@mirror.example.com/pve'];
        $data['data']['infos'][] = ['path' => '/etc/apt/sources.list.d/proxmox.sources', 'index' => 0, 'kind' => 'warning', 'property' => 'Suites', 'message' => 'old suite \'bookworm\' configured!'];
        // A repository that is off is no trouble.
        $data['data']['infos'][] = ['path' => '/etc/apt/sources.list.d/old.sources', 'index' => 0, 'kind' => 'warning', 'message' => 'not shown'];
        $data['data']['errors'][] = ['path' => '/etc/apt/sources.list.d/broken.sources', 'error' => 'parse error'];
        $this->fakeProxmox(['*/api2/json/nodes/pve1/apt/repositories' => Http::response($data)]);
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        $report = $cluster->nodes()->where('name', 'pve1')->sole()->packageReport;
        $this->assertSame(["old suite 'bookworm' configured!", 'parse error'], $report?->problems);
        $this->assertStringNotContainsString('secret', (string) json_encode($report->repositories));
    }

    public function test_the_page_lists_nodes_and_what_differs_in_a_cluster(): void
    {
        $cluster = Cluster::factory()->create(['name' => 'dc1']);
        [$a, $b] = [Node::factory()->for($cluster)->create(['name' => 'a']), Node::factory()->for($cluster)->create(['name' => 'b'])];
        self::report($a, ['updates_count' => 2, 'updates' => [['name' => 'x', 'title' => null, 'from' => '1', 'to' => '2', 'origin' => 'Debian'], ['name' => 'y', 'title' => null, 'from' => '1', 'to' => '2', 'origin' => 'Proxmox']], 'installed' => ['same' => '1.0', 'qemu-server' => '9.2.9', 'only-here' => '1']]);
        self::report($b, ['installed' => ['same' => '1.0', 'qemu-server' => '9.2.24']]);
        Node::factory()->create();

        $this->actingAs($this->admin)->get(route('admin.node-updates.index', ['cluster' => $cluster->uuid, 'node' => $a->uuid]))
            ->assertInertia(fn (Assert $page) => $page->component('admin/node-updates/Index')
                ->has('clusters', 1)->has('options', 2)
                ->where('clusters.0.nodes.0.pending', 2)
                ->where('clusters.0.nodes.0.pending_by_origin', ['Debian' => 1, 'Proxmox' => 1])
                ->where('clusters.0.differences', [['name' => 'qemu-server', 'versions' => [['version' => '9.2.24', 'nodes' => ['b']], ['version' => '9.2.9', 'nodes' => ['a']]]]])
                ->has('node.updates', 2));

        $this->get(route('admin.nodes.show', $a))->assertInertia(fn (Assert $page) => $page->where('system.pending_updates', 2));
    }

    public function test_nodes_outside_the_scope_stay_hidden(): void
    {
        [$mine, $other] = Node::factory()->count(2)->create()->all();
        $user = User::factory()->withTwoFactor()->withPermissions([Permission::NodesView])->create(['scope_all' => false]);
        DB::table('user_scopes')->insert(['user_id' => $user->id, 'scope_type' => 'node', 'scope_id' => $mine->id, 'effect' => 'include']);

        $this->actingAs($user)->get(route('admin.node-updates.index'))->assertInertia(fn (Assert $page) => $page->has('clusters', 1)->where('clusters.0.nodes.0.uuid', $mine->uuid));
        $this->get(route('admin.node-updates.index', ['node' => $other->uuid]))->assertNotFound();
        $this->post(route('admin.node-updates.read'))->assertForbidden();
    }

    public function test_reading_again_syncs_each_cluster_once(): void
    {
        Queue::fake();
        $cluster = Cluster::factory()->create();
        $nodes = Node::factory()->count(2)->for($cluster)->create();
        $nodes[0]->forceFill(['system' => ['kernel' => 'k', 'packages_at' => now()->toIso8601String()]])->save();

        $this->actingAs($this->admin)->post(route('admin.node-updates.read'), ['cluster' => $cluster->uuid])->assertRedirect();

        $this->assertSame(['kernel' => 'k', 'packages_at' => null], $nodes[0]->refresh()->system);
        Queue::assertPushed(SyncCluster::class, 1);
    }
}
