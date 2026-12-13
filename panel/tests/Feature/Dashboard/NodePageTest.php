<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/**
 * The node page and the cluster page's live figures (docs/adr/0059 §6).
 */
class NodePageTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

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
    }

    private function node(string $name): Node
    {
        return $this->cluster->nodes()->where('name', $name)->sole();
    }

    public function test_the_node_page_shows_one_node(): void
    {
        $node = $this->node('pve1');

        $this->get(route('admin.nodes.show', ['node' => $node, 'range' => 'day']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/nodes/Show')
                ->where('node.name', 'pve1')
                ->where('node.cluster.name', 'dc1')
                ->where('range', 'day')
                ->has('live.nodes', 1)
                ->where('live.nodes.0.cpu', 25)
                ->has('history', 2)
                ->has('recentTasks', 2)
                ->has('disks', 2)
                ->where('storages.0.name', $node->storages()->orderBy('name')->firstOrFail()->name)
                ->where('thresholds.memory', 85)
                ->where('servers.total', 0));
    }

    public function test_an_offline_node_shows_no_figures(): void
    {
        $this->get(route('admin.nodes.show', $this->node('pve2')))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('range', 'hour')
                ->where('live.nodes.0.cpu', null)
                ->where('history', []));
    }

    public function test_a_removed_node_has_no_page(): void
    {
        $node = $this->node('pve2');
        $node->delete();

        $this->get(route('admin.nodes.show', $node))->assertNotFound();
    }

    public function test_the_cluster_page_shows_its_nodes_live(): void
    {
        $this->get(route('admin.clusters.show', ['cluster' => $this->cluster, 'range' => 'week']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('range', 'week')
                ->has('live.nodes', 2)
                ->where('live.nodes.0.name', 'pve1')
                ->has('history', 2)
                ->where('thresholds.iowait', 30));
    }
}
