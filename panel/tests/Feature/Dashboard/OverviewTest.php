<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Dashboard\Overview;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\IpVersion;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Node;
use App\Models\Package;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/**
 * What the live dashboard shows (docs/adr/0059 §4), from LiveMetrics' cache.
 */
class OverviewTest extends TestCase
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

    public function test_it_shows_every_node_with_its_live_figures(): void
    {
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scope', null)
                ->where('range', 'hour')
                ->where('refreshSeconds', 30)
                ->where('live.totals.nodes', 2)
                ->where('live.totals.nodes_online', 1)
                ->where('live.nodes.0.name', 'pve1')
                ->where('live.nodes.0.cpu', 25)
                // 32 threads at 2899.998 MHz, a quarter of it in use.
                ->where('live.nodes.0.cpu_model', 'Example CPU')
                ->where('live.totals.cpu_total_mhz', 92800)
                ->where('live.totals.cpu_used_mhz', 23200)
                ->where('live.nodes.0.iowait_alert', false)
                ->where('live.nodes.1.name', 'pve2')
                ->where('live.nodes.1.cpu', null)
                ->has('history', 2)
                ->where('history.1.cpu', 25)
                ->where('history.1.memory', 50)
                ->where('history.1.time', 1765000060000)
                ->where('disks', [])
                ->where('thresholds.memory', 85));
    }

    public function test_one_node_shows_its_disks_and_its_own_tasks(): void
    {
        $this->get(route('admin.dashboard', ['scope' => $this->node('pve2')->uuid, 'range' => 'week']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('scope', $this->node('pve2')->uuid)
                ->where('range', 'week')
                ->where('live.totals.nodes', 1)
                ->where('history', [])
                // The Proxmox tasks of the fixture all ran on pve1.
                ->where('recentTasks', []));

        $this->get(route('admin.dashboard', ['scope' => $this->node('pve1')->uuid]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('disks', 2)
                ->where('disks.0.temperature_celsius', 41)
                ->has('recentTasks', 2));
    }

    public function test_an_unknown_scope_or_range_shows_everything_over_an_hour(): void
    {
        $this->get(route('admin.dashboard', ['scope' => 'nope', 'range' => 'year']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('scope', null)
                ->where('range', 'hour')
                ->where('live.totals.nodes', 2));
    }

    public function test_panel_and_proxmox_tasks_are_listed_newest_first(): void
    {
        $server = Server::factory()->create(['node_id' => $this->node('pve1')->id]);
        $task = new Task;
        $task->forceFill([
            'server_id' => $server->id,
            'type' => TaskType::Create,
            'status' => TaskStatus::Failed,
            'steps' => [],
            'error' => 'The guest agent did not answer.',
            'started_at' => now(),
            'finished_at' => now(),
        ])->save();

        $tasks = (new Overview(Node::query()->with('cluster')->get()))->tasks();

        $this->assertSame('panel', $tasks[0]['source']);
        $this->assertSame('failed', $tasks[0]['status']);
        $this->assertSame($server->hostname, $tasks[0]['server']['hostname'] ?? null);
        $this->assertFalse($tasks[0]['server']['terminated'] ?? null);
        // The backup the panel's token started is the panel's own; only root's tasks are listed.
        $this->assertSame(['qmstart', 'qmclone'], array_column(array_slice($tasks, 1), 'type'));
        $this->assertSame(['succeeded', 'failed'], array_column(array_slice($tasks, 1), 'status'));
        $this->assertSame('unable to create VM 102 - storage full', $tasks[2]['error']);
    }

    public function test_panel_tasks_stay_under_the_node_they_ran_on_after_a_move(): void
    {
        [$pve1, $pve2] = [$this->node('pve1'), $this->node('pve2')];
        $server = Server::factory()->create(['node_id' => $pve1->id, 'cluster_id' => $pve1->cluster_id]);
        $ran = app(TaskRunner::class)->start($server, TaskType::Reboot, dispatch: false);
        $this->assertSame($pve1->id, $ran->node_id);
        // A task queued before the node was recorded follows the server.
        $older = new Task;
        $older->forceFill(['server_id' => $server->id, 'type' => TaskType::Create, 'status' => TaskStatus::Succeeded, 'steps' => [], 'started_at' => now()->subHour()])->save();
        $ran->forceFill(['status' => TaskStatus::Succeeded])->save();

        $server->forceFill(['node_id' => $pve2->id])->save();

        $all = collect((new Overview(Node::query()->with('cluster')->get()))->tasks(source: 'panel'));
        $this->assertSame([$ran->uuid => 'pve1', $older->uuid => 'pve2'], $all->pluck('node', 'id')->all());

        $onPve1 = (new Overview(Node::query()->with('cluster')->whereKey($pve1->id)->get()))->tasks(source: 'panel');
        $this->assertSame([$ran->uuid], array_column($onPve1, 'id'));
        $onPve2 = (new Overview(Node::query()->with('cluster')->whereKey($pve2->id)->get()))->tasks(source: 'panel');
        $this->assertSame([$older->uuid], array_column($onPve2, 'id'));

        // A node removed later still names its tasks.
        $pve1->delete();
        $all = collect((new Overview(Node::query()->withTrashed()->with('cluster')->get()))->tasks(source: 'panel'));
        $this->assertSame('pve1', $all->firstWhere('id', $ran->uuid)['node'] ?? null);
    }

    public function test_proxmox_tasks_of_the_panels_servers_link_to_them(): void
    {
        $pve1 = $this->node('pve1');
        $server = Server::factory()->create(['node_id' => $pve1->id, 'cluster_id' => $pve1->cluster_id, 'vmid' => 101]);

        $tasks = (new Overview(Node::query()->with('cluster')->get()))->tasks();
        $start = collect($tasks)->firstWhere('type', 'qmstart');

        $this->assertSame(['uuid' => $server->uuid, 'hostname' => $server->hostname], $start['server'] ?? null);
        $this->assertNull(collect($tasks)->firstWhere('type', 'qmclone')['server'] ?? null);
    }

    public function test_tasks_are_filtered_and_listed_further_on_request(): void
    {
        $server = Server::factory()->create(['node_id' => $this->node('pve1')->id]);
        foreach ([TaskStatus::Failed, TaskStatus::Succeeded] as $status) {
            (new Task)->forceFill(['server_id' => $server->id, 'type' => TaskType::Create, 'status' => $status, 'steps' => [], 'started_at' => now()])->save();
        }

        $this->get(route('admin.dashboard', ['tasks_source' => 'panel', 'tasks_status' => 'failed', 'tasks_limit' => 9999]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tasksQuery', ['limit' => Overview::MAX_TASKS, 'source' => 'panel', 'status' => 'failed'])
                ->has('recentTasks', 1)
                ->where('recentTasks.0.status', 'failed'));

        $proxmox = (new Overview(Node::query()->with('cluster')->get()))->tasks(source: 'proxmox', status: 'succeeded');
        $this->assertSame(['proxmox'], array_values(array_unique(array_column($proxmox, 'source'))));
        $this->assertSame(['succeeded'], array_values(array_unique(array_column($proxmox, 'status'))));

        $this->get(route('admin.dashboard', ['tasks_source' => 'evil', 'tasks_status' => 'x', 'tasks_limit' => -3]))
            ->assertInertia(fn (Assert $page) => $page->where('tasksQuery', ['limit' => Overview::TASKS, 'source' => null, 'status' => null]));
    }

    public function test_it_counts_the_ipv4_addresses_and_the_most_sold_packages(): void
    {
        $pool = IpPool::factory()->create(['version' => IpVersion::V4]);
        $taken = $pool->addresses()->create(['address' => '192.0.2.10']);
        $reserved = $pool->addresses()->create(['address' => '192.0.2.11']);
        foreach (range(12, 19) as $last) {
            $pool->addresses()->create(['address' => "192.0.2.{$last}"]);
        }
        $package = Package::factory()->create(['name' => 'Small']);
        $server = Server::factory()->create(['node_id' => $this->node('pve1')->id, 'package_id' => $package->id]);
        $taken->forceFill(['server_id' => $server->id])->save();
        $reserved->forceFill(['is_reserved' => true])->save();

        $ip = Overview::ipAddresses();
        $this->assertSame(['total' => 10, 'used' => 1, 'reserved' => 1, 'percent' => 20, 'warning' => 80, 'critical' => 90], $ip);

        $top = Overview::for()->top();
        $this->assertSame([['uuid' => $package->uuid, 'name' => 'Small', 'count' => 1]], $top['packages']);
    }
}
