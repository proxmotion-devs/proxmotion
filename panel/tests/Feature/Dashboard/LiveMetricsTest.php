<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Models\Cluster;
use App\Models\ErrorGroup;
use App\Models\Node;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesProxmox;
use Tests\Concerns\ReadsNumbersAsStrings;
use Tests\TestCase;

/**
 * The dashboard's live figures, read in the background (docs/adr/0059).
 */
class LiveMetricsTest extends TestCase
{
    use FakesProxmox, ReadsNumbersAsStrings, RefreshDatabase;

    private Cluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = Cluster::factory()->create(['name' => 'dc1']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fake(array $overrides = []): void
    {
        $this->fakeProxmox($overrides + [
            '*/api2/json/nodes/*/status' => $this->proxmoxFixture('node-status'),
            '*/api2/json/nodes/*/rrddata?timeframe=hour*' => $this->proxmoxFixture('node-rrddata-hour'),
            '*/api2/json/nodes/*/rrddata?timeframe=day*' => $this->proxmoxFixture('node-rrddata-hour'),
            '*/api2/json/nodes/*/rrddata?timeframe=week*' => $this->proxmoxFixture('node-rrddata-hour'),
            '*/api2/json/cluster/tasks' => $this->proxmoxFixture('cluster-tasks'),
        ]);
        app(ClusterSynchronizer::class)->sync($this->cluster);
    }

    private function pve1(): Node
    {
        return $this->cluster->nodes()->where('name', 'pve1')->sole();
    }

    public function test_it_reads_what_each_node_is_doing()
    {
        $this->fake();

        $this->artisan('nodes:stats', ['--force' => true])->assertSuccessful();

        $live = LiveMetrics::cluster($this->cluster->id);
        $pve1 = $live['nodes'][$this->pve1()->id];
        $this->assertNull($live['error']);
        $this->assertSame(25.0, $pve1['cpu']);
        $this->assertSame(4.0, $pve1['iowait']);
        $this->assertSame([2.5, 2.1, 1.9], $pve1['load']);
        $this->assertSame(32, $pve1['cpus']);
        $this->assertSame(68719476736, $pve1['memory_used']);
        $this->assertSame(4294967296, $pve1['ksm_bytes']);
        // The newest RRD point with data, not the empty one after it.
        $this->assertSame(2500000.0, $pve1['net_in']);
        $this->assertSame(500000.0, $pve1['net_out']);
        // Guests from /cluster/resources, templates left out.
        $this->assertSame(1, $pve1['vms_running']);

        // The offline node is not asked.
        $pve2 = $live['nodes'][$this->cluster->nodes()->where('name', 'pve2')->sole()->id];
        $this->assertFalse($pve2['online']);
        $this->assertNull($pve2['cpu']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/nodes/pve2/status'));

        // Newest task first; the running one has no status, the failed one is marked.
        $this->assertSame('vzdump', $live['tasks'][0]['type']);
        $this->assertTrue($live['tasks'][0]['running']);
        $this->assertTrue($live['tasks'][2]['failed']);
        $this->assertFalse($live['tasks'][1]['failed']);

        $history = LiveMetrics::history($this->pve1()->id, 'hour');
        $this->assertCount(2, $history);
        $this->assertSame([1765000060, 25.0, 4.0, 50.0, 2500000.0, 500000.0], array_slice($history[1], 0, 6));
    }

    public function test_disk_rates_come_from_the_change_of_the_guests_counters()
    {
        $guests = fn (int $read, int $write, int $uptime) => Http::response(['data' => [
            ['vmid' => 101, 'node' => 'pve1', 'type' => 'qemu', 'status' => 'running', 'template' => 0, 'maxcpu' => 2, 'maxmem' => 2147483648,
                'diskread' => $read, 'diskwrite' => $write, 'uptime' => $uptime],
        ]]);

        $counters = [0, 0, 100];
        $this->fake(['*/api2/json/cluster/resources?type=vm' => function () use (&$counters, $guests) {
            return $guests(...$counters);
        }]);
        $node = $this->pve1()->id;

        $this->travelTo(now());
        $counters = [1000, 2000, 100];
        app(LiveMetrics::class)->collect($this->cluster->refresh());
        $this->assertSame(0.0, LiveMetrics::cluster($this->cluster->id)['nodes'][$node]['disk_read']);

        $this->travel(30)->seconds();
        $counters = [31000, 62000, 130];
        app(LiveMetrics::class)->collect($this->cluster);
        $pve1 = LiveMetrics::cluster($this->cluster->id)['nodes'][$node];
        $this->assertSame(1000.0, $pve1['disk_read']);
        $this->assertSame(2000.0, $pve1['disk_write']);
        $this->assertSame(2, $pve1['vcpus_sold']);
        $this->assertSame(2147483648, $pve1['memory_sold']);

        // Restarted: counters start again, nothing negative.
        $this->travel(30)->seconds();
        $counters = [10, 10, 5];
        app(LiveMetrics::class)->collect($this->cluster);
        $this->assertSame(0.0, LiveMetrics::cluster($this->cluster->id)['nodes'][$node]['disk_read']);
    }

    /**
     * Proxmox renews the counters of /cluster/resources about every ten
     * seconds, with the guest's uptime: a collection eight seconds after the
     * previous one that sees one such step divides by those ten seconds.
     */
    public function test_rates_use_the_time_between_proxmoxs_readings_not_between_collections()
    {
        $reading = [0, 100];
        $this->fake(['*/api2/json/cluster/resources?type=vm' => function () use (&$reading) {
            [$bytes, $uptime] = $reading;

            return Http::response(['data' => [
                ['vmid' => 101, 'name' => 'busy', 'node' => 'pve1', 'type' => 'qemu', 'status' => 'running', 'template' => 0, 'diskread' => $bytes, 'diskwrite' => 0, 'uptime' => $uptime, 'netin' => $bytes, 'netout' => 2 * $bytes],
            ]]);
        }]);
        $node = $this->pve1()->id;

        $this->travelTo(now());
        app(LiveMetrics::class)->collect($this->cluster->refresh());

        $this->travel(8)->seconds();
        $reading = [250000000, 110];
        app(LiveMetrics::class)->collect($this->cluster);
        $pve1 = LiveMetrics::cluster($this->cluster->id)['nodes'][$node];
        $this->assertSame(25000000.0, $pve1['guest_net_in']);
        $this->assertSame(50000000.0, $pve1['guest_net_out']);
        $this->assertSame(25000000.0, $pve1['disk_read']);

        // Not renewed yet: the same reading keeps its rates instead of showing nothing.
        $this->travel(8)->seconds();
        app(LiveMetrics::class)->collect($this->cluster);
        $this->assertSame(25000000.0, LiveMetrics::cluster($this->cluster->id)['nodes'][$node]['guest_net_in']);

        // The next step is counted from the reading Proxmox made, not from the skipped collection.
        $this->travel(8)->seconds();
        $reading = [350000000, 120];
        app(LiveMetrics::class)->collect($this->cluster);
        $this->assertSame(10000000.0, LiveMetrics::cluster($this->cluster->id)['nodes'][$node]['guest_net_in']);
    }

    public function test_the_guests_with_the_most_traffic_are_kept_heaviest_first()
    {
        $bytes = 0;
        $this->fake(['*/api2/json/cluster/resources?type=vm' => function () use (&$bytes) {
            return Http::response(['data' => [
                ['vmid' => 101, 'name' => 'quiet', 'node' => 'pve1', 'type' => 'qemu', 'status' => 'running', 'template' => 0, 'diskread' => 0, 'diskwrite' => 0, 'uptime' => $bytes > 0 ? 110 : 100, 'netin' => $bytes, 'netout' => 0],
                ['vmid' => 102, 'name' => 'busy', 'node' => 'pve1', 'type' => 'qemu', 'status' => 'running', 'template' => 0, 'diskread' => 0, 'diskwrite' => 0, 'uptime' => $bytes > 0 ? 110 : 100, 'netin' => 10 * $bytes, 'netout' => 3 * $bytes],
                ['vmid' => 103, 'name' => 'off', 'node' => 'pve1', 'type' => 'qemu', 'status' => 'stopped', 'template' => 0],
            ]]);
        }]);

        $this->travelTo(now());
        app(LiveMetrics::class)->collect($this->cluster->refresh());
        $this->assertSame([], LiveMetrics::cluster($this->cluster->id)['traffic']);

        $this->travel(10)->seconds();
        $bytes = 1000;
        app(LiveMetrics::class)->collect($this->cluster);
        $traffic = LiveMetrics::cluster($this->cluster->id)['traffic'];

        $this->assertSame(['busy', 'quiet'], array_column($traffic, 'name'));
        $this->assertSame(1000.0, $traffic[0]['in']);
        $this->assertSame(300.0, $traffic[0]['out']);
        $this->assertSame(100.0, $traffic[1]['in']);
        $pve1 = LiveMetrics::cluster($this->cluster->id)['nodes'][$this->pve1()->id];
        $this->assertSame(1100.0, $pve1['guest_net_in']);
        $this->assertSame(300.0, $pve1['guest_net_out']);
    }

    public function test_guests_outside_the_resource_pool_are_not_counted_shown_or_in_the_tasks()
    {
        $this->cluster->forceFill(['resource_pool' => 'proxmotion'])->save();
        $bytes = 0;
        $guest = fn (int $vmid, string $name, ?string $pool, int $bytes) => ['vmid' => $vmid, 'name' => $name, 'node' => 'pve1', 'type' => 'qemu', 'status' => 'running', 'template' => 0, 'pool' => $pool,
            'maxcpu' => 2, 'maxmem' => 2147483648, 'diskread' => 0, 'diskwrite' => 0, 'uptime' => $bytes > 0 ? 110 : 100, 'netin' => $bytes, 'netout' => $bytes];
        $this->fake([
            '*/api2/json/cluster/resources?type=vm' => function () use (&$bytes, $guest) {
                return Http::response(['data' => [
                    $guest(101, 'ours', 'proxmotion', $bytes),
                    // Proxmox Backup Server and someone else's VM, readable by an old token.
                    $guest(102, 'pbs', null, $bytes),
                    $guest(103, 'theirs', 'other', $bytes),
                    ['vmid' => 9000, 'name' => 'template', 'node' => 'pve1', 'type' => 'qemu', 'status' => 'stopped', 'template' => 1],
                ]]);
            },
            '*/api2/json/cluster/tasks' => Http::response(['data' => [
                ['upid' => 'UPID:pve1:1:1:1:qmstart:101:root@pam:', 'node' => 'pve1', 'type' => 'qmstart', 'id' => '101', 'starttime' => 300, 'endtime' => 301, 'status' => 'OK'],
                ['upid' => 'UPID:pve1:1:1:1:vzdump:102:root@pam:', 'node' => 'pve1', 'type' => 'vzdump', 'id' => '102', 'starttime' => 200, 'endtime' => 201, 'status' => 'failed'],
                ['upid' => 'UPID:pve1:1:1:1:qmstop:103:root@pam:', 'node' => 'pve1', 'type' => 'qmstop', 'id' => '103', 'starttime' => 100, 'endtime' => 101, 'status' => 'OK'],
            ]]),
        ]);

        $this->travelTo(now());
        app(LiveMetrics::class)->collect($this->cluster->refresh());
        $this->travel(10)->seconds();
        $bytes = 1000;
        app(LiveMetrics::class)->collect($this->cluster);

        $live = LiveMetrics::cluster($this->cluster->id);
        $pve1 = $live['nodes'][$this->pve1()->id];
        $this->assertSame(1, $pve1['vms_running']);
        $this->assertSame(2, $pve1['vcpus_sold']);
        $this->assertSame(['ours'], array_column($live['traffic'], 'name'));
        $this->assertSame(100.0, $pve1['guest_net_in']);
        $this->assertSame(['101'], array_column($live['tasks'], 'id'));
    }

    public function test_an_unreachable_cluster_keeps_its_last_figures_with_the_error()
    {
        $vms = $this->proxmoxFixture('cluster-resources-vm');
        $this->fake(['*/api2/json/cluster/resources?type=vm' => Http::sequence()
            ->pushResponse($vms)->pushResponse($this->proxmoxFixture('cluster-resources-vm'))
            ->pushStatus(500)->pushStatus(500)->pushStatus(500)]);
        Sleep::fake();
        Artisan::call('nodes:stats', ['--force' => true]);
        $cpu = LiveMetrics::cluster($this->cluster->id)['nodes'][$this->pve1()->id]['cpu'];

        $this->artisan('nodes:stats', ['--force' => true])->assertFailed();

        $live = LiveMetrics::cluster($this->cluster->id);
        $this->assertNotNull($live['error']);
        $this->assertSame($cpu, $live['nodes'][$this->pve1()->id]['cpu']);
    }

    public function test_a_cluster_out_of_reach_is_the_error_of_its_sync()
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        Sleep::fake();

        $this->artisan('nodes:stats', ['--force' => true])->assertFailed();

        $error = ErrorGroup::query()->sole();
        $this->assertSame(['sync', 'cluster', 'proxmox_unreachable', 1], [$error->source, $error->operation, $error->code, $error->occurrences]);
    }

    public function test_runs_inside_the_interval_are_skipped()
    {
        $this->useStringNumberCache();
        $this->fake();
        Cache::forever('dashboard.collected_at', time());
        // The sync of fake() has read it once (docs/adr/0098).
        $reads = fn (): int => Http::recorded(fn ($request) => str_contains($request->url(), '/nodes/pve1/status'))->count();
        $before = $reads();

        $this->artisan('nodes:stats')->assertSuccessful();

        $this->assertSame($before, $reads());
    }
}
