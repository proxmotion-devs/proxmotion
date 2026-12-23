<?php

namespace Tests\Feature\Usage;

use App\Domain\Usage\UsageHistory;
use App\Domain\Usage\UsageInterruptions;
use App\Domain\Usage\UsageRollups;
use App\Jobs\RecoverUsage;
use App\Models\ErrorGroup;
use App\Models\Server;
use App\Models\TrafficPeriod;
use App\Models\UsageRollup;
use App\Models\UsageSample;
use App\Models\User;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Hours and days rolled up from the samples, and the history of a server (docs/adr/0050).
 */
class UsageHistoryTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private int $netIn = 0;

    private int $uptime = 3600;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-15 11:50:00'));
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addVm(100, 'web1.example.com')->install();
        $this->server = Server::factory()->for($this->node)->create(['vmid' => 100]);
    }

    /**
     * One collection after the counters grew by $in received bytes (and half of it sent).
     */
    private function collect(int $in = 0, float $cpu = 0.5): void
    {
        $this->netIn += $in;
        $this->uptime += 300;
        $this->proxmox->stats[100] = [
            'cpu' => $cpu,
            'mem' => 1024 ** 3,
            'maxmem' => 4 * 1024 ** 3,
            'netin' => $this->netIn,
            'netout' => intdiv($this->netIn, 2),
            'diskread' => 0,
            'diskwrite' => 0,
            'uptime' => $this->uptime,
        ];

        $this->artisan('usage:collect')->assertSuccessful();
    }

    private function rollup(string $resolution, string $start): UsageRollup
    {
        return UsageRollup::query()
            ->where('server_id', $this->server->id)
            ->where('resolution', $resolution)
            ->where('starts_at', Carbon::parse($start))
            ->sole();
    }

    public function test_samples_keep_their_bytes_and_are_rolled_up_into_hours_and_days()
    {
        $this->collect(); // 11:50, the first: counts nothing.
        $this->travel(5)->minutes();
        $this->collect(in: 3_000_000, cpu: 0.2); // 11:55
        $this->travel(5)->minutes();
        $this->collect(in: 1_000_000, cpu: 0.6); // 12:00

        $sample = UsageSample::query()->latest('id')->firstOrFail();
        $this->assertSame(1_000_000, $sample->net_in_bytes);
        $this->assertSame(500_000, $sample->net_out_bytes);

        $eleven = $this->rollup(UsageRollup::HOUR, '2026-10-15 11:00:00');
        $this->assertSame(2, $eleven->samples);
        $this->assertSame(35.0, $eleven->cpu_percent);
        $this->assertSame(25.0, $eleven->memory_percent);
        $this->assertSame(3_000_000, $eleven->in_bytes);
        $this->assertSame(1_500_000, $eleven->out_bytes);

        $noon = $this->rollup(UsageRollup::HOUR, '2026-10-15 12:00:00');
        $this->assertSame(1, $noon->samples);
        $this->assertSame(60.0, $noon->cpu_percent);

        // The day weighs each hour by its samples: (35 × 2 + 60) / 3.
        $day = $this->rollup(UsageRollup::DAY, '2026-10-15 00:00:00');
        $this->assertSame(3, $day->samples);
        $this->assertSame(43.3, $day->cpu_percent);
        $this->assertSame(4_000_000, $day->in_bytes);
        $this->assertSame(2_000_000, $day->out_bytes);
    }

    public function test_repeating_a_rollup_counts_nothing_twice()
    {
        $this->collect();
        $this->travel(5)->minutes();
        $this->collect(in: 3_000_000);

        app(UsageRollups::class)->roll([$this->server->id]);
        app(UsageRollups::class)->roll([$this->server->id]);

        $this->assertSame(2, UsageRollup::query()->count(), 'One hour and one day.');
        $this->assertSame(3_000_000, $this->rollup(UsageRollup::DAY, '2026-10-15 00:00:00')->in_bytes);
    }

    public function test_the_last_samples_of_an_hour_are_counted_after_it_ended()
    {
        $this->collect(); // 11:50
        $this->travel(5)->minutes();
        $this->collect(in: 1_000_000); // 11:55
        // A sample of 11:58 that the 11:55 run did not see yet.
        UsageSample::query()->insert(['server_id' => $this->server->id, 'sampled_at' => now()->addMinutes(3), 'status' => 'running', 'net_in_bytes' => 500_000, 'net_out_bytes' => 0]);
        $this->travel(5)->minutes();
        $this->collect(in: 0); // 12:00

        $this->assertSame(1_500_000, $this->rollup(UsageRollup::HOUR, '2026-10-15 11:00:00')->in_bytes);
    }

    public function test_hours_and_days_are_pruned_after_their_time()
    {
        UsageRollup::query()->insert([
            ['server_id' => $this->server->id, 'resolution' => 'hour', 'starts_at' => now()->subDays(36), 'samples' => 12],
            ['server_id' => $this->server->id, 'resolution' => 'hour', 'starts_at' => now()->subDays(30), 'samples' => 12],
            ['server_id' => $this->server->id, 'resolution' => 'day', 'starts_at' => now()->subDays(36), 'samples' => 288],
            ['server_id' => $this->server->id, 'resolution' => 'day', 'starts_at' => now()->subDays(401), 'samples' => 288],
        ]);

        $this->artisan('model:prune', ['--model' => [UsageRollup::class]])->assertSuccessful();

        $this->assertSame(
            [['hour', 30], ['day', 36]],
            UsageRollup::query()->orderBy('id')->get()->map(fn (UsageRollup $rollup) => [$rollup->resolution, (int) round($rollup->starts_at->diffInDays(now()))])->all(),
        );
    }

    public function test_the_day_range_gives_samples_and_hourly_traffic()
    {
        $this->collect();
        $this->travel(5)->minutes();
        $this->collect(in: 3_000_000);
        $this->travel(5)->minutes();
        $this->collect(in: 1_000_000);

        $history = app(UsageHistory::class)->for($this->server, 'day');

        $this->assertSame('day', $history['range']);
        $this->assertSame(300, $history['interval_seconds']);
        $this->assertCount(3, $history['points']);
        $this->assertSame('2026-10-15T11:55:00+00:00', $history['points'][1]['time']);
        $this->assertSame(3_000_000, $history['points'][1]['in_bytes']);
        $this->assertSame('hour', $history['traffic']['interval']);
        $this->assertSame(
            [['2026-10-15T11:00:00+00:00', '2026-10-15T12:00:00+00:00', 4_500_000], ['2026-10-15T12:00:00+00:00', '2026-10-15T13:00:00+00:00', 1_500_000]],
            array_map(fn (array $bucket) => [$bucket['start'], $bucket['end'], $bucket['counted_bytes']], $history['traffic']['buckets']),
        );
    }

    public function test_longer_ranges_give_hours_and_days()
    {
        UsageRollup::query()->insert([
            ['server_id' => $this->server->id, 'resolution' => 'hour', 'starts_at' => '2026-10-07 10:00:00', 'samples' => 12, 'cpu_percent' => 10, 'in_bytes' => 1, 'out_bytes' => 0],
            ['server_id' => $this->server->id, 'resolution' => 'hour', 'starts_at' => '2026-10-15 10:00:00', 'samples' => 12, 'cpu_percent' => 20, 'in_bytes' => 2, 'out_bytes' => 0],
            ['server_id' => $this->server->id, 'resolution' => 'day', 'starts_at' => '2026-10-07 00:00:00', 'samples' => 288, 'cpu_percent' => 30, 'in_bytes' => 3, 'out_bytes' => 0],
            ['server_id' => $this->server->id, 'resolution' => 'day', 'starts_at' => '2026-10-14 00:00:00', 'samples' => 288, 'cpu_percent' => 40, 'in_bytes' => 4, 'out_bytes' => 1],
        ]);

        $week = app(UsageHistory::class)->for($this->server, 'week');
        $this->assertSame(3600, $week['interval_seconds']);
        $this->assertSame([20.0], array_column($week['points'], 'cpu_percent'), 'The 7th of October is more than a week ago.');
        $this->assertSame('day', $week['traffic']['interval']);
        $this->assertSame([['2026-10-14T00:00:00+00:00', '2026-10-15T00:00:00+00:00', 5]], array_map(fn (array $bucket) => [$bucket['start'], $bucket['end'], $bucket['counted_bytes']], $week['traffic']['buckets']));

        $month = app(UsageHistory::class)->for($this->server, 'month');
        $this->assertSame([10.0, 20.0], array_column($month['points'], 'cpu_percent'));

        $year = app(UsageHistory::class)->for($this->server, 'year');
        $this->assertSame(86400, $year['interval_seconds']);
        $this->assertSame([30.0, 40.0], array_column($year['points'], 'cpu_percent'));
    }

    public function test_the_year_range_gives_the_traffic_of_the_last_twelve_periods()
    {
        config(['proxmotion.usage.traffic_counted' => 'out']);
        TrafficPeriod::query()->insert([
            ['server_id' => $this->server->id, 'period_start' => '2025-10-01', 'in_bytes' => 1, 'out_bytes' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['server_id' => $this->server->id, 'period_start' => '2025-11-01', 'in_bytes' => 2, 'out_bytes' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['server_id' => $this->server->id, 'period_start' => '2026-10-01', 'in_bytes' => 4, 'out_bytes' => 5, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $traffic = app(UsageHistory::class)->for($this->server, 'year')['traffic'];

        $this->assertSame('period', $traffic['interval']);
        $this->assertSame(
            [['2025-11-01T00:00:00+00:00', '2025-12-01T00:00:00+00:00', 3], ['2026-10-01T00:00:00+00:00', '2026-11-01T00:00:00+00:00', 5]],
            array_map(fn (array $bucket) => [$bucket['start'], $bucket['end'], $bucket['counted_bytes']], $traffic['buckets']),
        );
    }

    public function test_only_operations_of_this_server_during_missing_measurements_are_listed(): void
    {
        $this->collect();
        $other = Server::factory()->for($this->node)->create(['vmid' => 101]);
        foreach ([$this->server, $other] as $server) {
            $server->tasks()->forceCreate(['type' => $server === $other ? 'stop' : 'reinstall', 'status' => 'succeeded', 'steps' => [], 'started_at' => now()->addMinute(), 'finished_at' => now()->addMinutes(4)]);
        }
        $this->travel(15)->minutes();
        $this->collect();
        $this->travel(15)->minutes();
        $this->collect();

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->getJson(route('admin.servers.usage', ['server' => $this->server, 'range' => 'day']))
            ->assertOk()->assertJsonCount(2, 'gaps')
            ->assertJsonPath('gaps.0.operations', ['reinstall'])
            ->assertJsonPath('gaps.1.operations', []);
    }

    public function test_recovery_is_scoped_to_the_current_vm_and_does_not_charge_traffic(): void
    {
        $this->server->forceFill(['memory_mib' => 1024, 'provisioned_at' => now()])->save();
        $this->collect();
        $time = now()->getTimestamp();
        $error = new ProxmoxUnreachable('private error');
        foreach ([0, 5, 10] as $minutes) {
            UsageInterruptions::record([$this->server], now()->toImmutable()->addMinutes($minutes), $error);
        }

        $this->proxmox->rrd[100] = [];
        foreach ([-60, 0, 240, 300, 540, 600] as $offset) {
            $this->proxmox->rrd[100][] = ['time' => $time + $offset, 'cpu' => 0.25, 'mem' => 512 * 1048576, 'netin' => 1000];
        }
        $this->travel(15)->minutes();
        $job = new RecoverUsage($this->server->id);
        $this->proxmox->vms[100]['config']['description'] = 'Server 11111111-1111-4111-8111-111111111111';
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('usage_samples', 1);
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->collect(1234);
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('usage_samples', 4);
        $this->assertSame(2, UsageSample::where('status', 'rrd')->count());
        $this->assertDatabaseHas('usage_samples', ['status' => 'rrd', 'memory_percent' => 50, 'net_in_bytes' => null]);
        $this->assertSame(1234, (int) TrafficPeriod::sum('in_bytes'));
        $this->assertSame(1234, (int) UsageRollup::where('resolution', 'hour')->sum('in_bytes'));
        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->getJson(route('admin.servers.usage', ['server' => $this->server, 'range' => 'day']))
            ->assertOk()->assertJsonPath('interruptions.1.reason', 'unreachable')
            ->assertJsonPath('interruptions.1.recovered', true)->assertDontSee('private error');
    }

    public function test_collection_timeout_is_visible_and_repaired_on_the_next_success(): void
    {
        $this->collect();
        $this->travel(5)->minutes();
        $slot = now()->getTimestamp();
        $this->proxmox->timeouts['GET #/cluster/resources#'] = 10;
        $this->artisan('usage:collect')->assertFailed();
        $this->assertSame(['sync', 'proxmox_unreachable'], array_values(ErrorGroup::query()->sole()->only(['source', 'code'])));
        $this->assertDatabaseHas('usage_interruptions', ['server_id' => $this->server->id, 'reason' => 'unreachable', 'recovered' => false]);
        $this->proxmox->timeouts = [];
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->proxmox->rrd[100] = [
            ['time' => $slot - 60, 'cpu' => 0.8],
            ['time' => $slot, 'cpu' => 0.35],
        ];
        $this->travel(5)->minutes();
        $this->collect();
        $this->assertDatabaseHas('usage_samples', ['server_id' => $this->server->id, 'status' => 'rrd', 'cpu_percent' => 35]);
        $this->assertDatabaseHas('usage_interruptions', ['server_id' => $this->server->id, 'recovered' => true]);
    }

    public function test_matching_vmid_and_current_notes_cannot_import_an_earlier_tenants_minute(): void
    {
        $time = now()->getTimestamp();
        $this->server->forceFill(['created_at' => now()->subSeconds(20), 'provisioned_at' => null])->save();
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        foreach ([-300, 0] as $offset) {
            UsageInterruptions::record([$this->server], now()->toImmutable()->addSeconds($offset), new ProxmoxUnreachable);
            $this->proxmox->rrd[100][] = ['time' => $time + $offset - 60, 'cpu' => 0.9];
            $this->proxmox->rrd[100][] = ['time' => $time + $offset, 'cpu' => 0.9];
        }
        $this->travel(5)->minutes();
        app()->call([new RecoverUsage($this->server->id), 'handle']);
        $this->assertDatabaseCount('usage_samples', 0);
    }

    public function test_scheduler_downtime_recovers_only_complete_owned_half_hours_without_traffic(): void
    {
        $this->server->forceFill(['provisioned_at' => now(), 'memory_mib' => 1024])->save();
        $this->collect();
        $start = now()->addMinutes(10)->getTimestamp();
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->proxmox->rrd[100] = [
            ['time' => $start - 1800, 'cpu' => 0.99],
            ['time' => $start, 'cpu' => 0.98],
            ['time' => $start + 1800, 'cpu' => 0.2, 'mem' => 512 * 1048576],
            ['time' => $start + 3600, 'cpu' => 0.4, 'mem' => 512 * 1048576],
        ];
        $this->travel(29)->days();
        UsageSample::query()->delete();
        $this->collect(3000);
        $hour = $this->rollup('hour', '2026-10-15 12:00:00');
        $this->assertSame(30.0, $hour->cpu_percent);
        $this->assertSame(50.0, $hour->memory_percent);
        $this->assertSame(0, $hour->in_bytes);
        $this->assertDatabaseCount('usage_samples', 1);
        $this->assertDatabaseHas('usage_interruptions', ['reason' => 'paused', 'coarse' => true, 'recovered' => true]);
        $this->assertSame(3000, (int) TrafficPeriod::sum('in_bytes'));
        $this->assertSame(3000, (int) UsageRollup::where('resolution', 'hour')->sum('in_bytes'));
        $this->assertDatabaseMissing('usage_rollups', ['cpu_percent' => 98]);
        $this->assertDatabaseMissing('usage_rollups', ['cpu_percent' => 99]);
    }

    public function test_a_missing_collection_does_not_require_an_api_error_to_recover(): void
    {
        $this->collect();
        $time = now()->getTimestamp();
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->proxmox->rrd[100] = [['time' => $time + 240], ['time' => $time + 300, 'cpu' => 0.42]];
        $this->travel(10)->minutes();
        $this->collect();
        $this->assertDatabaseHas('usage_samples', ['status' => 'rrd', 'cpu_percent' => 42]);
        $this->assertDatabaseHas('usage_interruptions', ['reason' => 'paused', 'recovered' => true]);
    }

    public function test_an_interrupted_slot_already_holding_a_sample_is_marked_recovered_without_a_duplicate(): void
    {
        $this->collect();
        $time = now()->getTimestamp();
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->proxmox->rrd[100] = [['time' => $time + 240, 'cpu' => 0.1], ['time' => $time + 300, 'cpu' => 0.42]];
        $this->travel(5)->minutes();
        $this->collect();
        UsageInterruptions::record([$this->server], now()->toImmutable(), new ProxmoxUnreachable);
        $this->travel(5)->minutes();
        app()->call([new RecoverUsage($this->server->id), 'handle']);
        $this->assertSame(0, UsageSample::where('status', 'rrd')->count());
        $this->assertDatabaseCount('usage_samples', 2);
        $this->assertDatabaseHas('usage_interruptions', ['server_id' => $this->server->id, 'recovered' => true]);
        $this->assertDatabaseMissing('usage_interruptions', ['server_id' => $this->server->id, 'recovered' => false]);
    }

    public function test_a_cluster_staggers_at_most_fifty_repairs_and_keeps_one_range_per_server(): void
    {
        Queue::fake();
        $cluster = $this->server->cluster;
        $servers = Server::factory()->count(54)->for($this->node)->sequence(fn ($sequence) => ['vmid' => 200 + $sequence->index])->create();
        $first = now()->toImmutable();
        UsageInterruptions::checkpoint($cluster, $servers, $first);
        $this->travel(40)->days();
        UsageInterruptions::checkpoint($cluster->fresh(), $servers, now()->toImmutable());
        $this->assertDatabaseCount('usage_interruptions', 54);
        $this->assertDatabaseHas('usage_interruptions', ['slot' => now()->subDays(30), 'ends_at' => now()]);
        UsageInterruptions::resume($cluster, $servers->modelKeys());
        Queue::assertPushed(RecoverUsage::class, 50);
        Queue::assertPushed(RecoverUsage::class, fn ($job) => $job->delay === 245);
    }

    public function test_repairs_a_worker_starts_early_are_not_skipped_but_a_burst_is(): void
    {
        $servers = Server::factory()->count(3)->for($this->node)->sequence(fn ($sequence) => ['vmid' => 200 + $sequence->index])->create();
        UsageInterruptions::record($servers->all(), now()->toImmutable(), new ProxmoxUnreachable);
        $this->travel(15)->minutes();
        $tried = fn (int $index): bool => DB::table('usage_interruptions')->where('server_id', $servers[$index]->id)->whereNotNull('retry_at')->exists();
        $repair = fn (int $index) => app()->call([(new RecoverUsage($servers[$index]->id))->withFakeQueueInteractions(), 'handle']);

        $repair(0);
        $repair(1);
        $this->assertTrue($tried(0));
        $this->assertFalse($tried(1));

        // Five seconds apart in the queue, less the three an idle worker may sleep.
        $this->travel(UsageInterruptions::SPACING - 3)->seconds();
        $repair(2);
        $this->assertTrue($tried(2));
    }

    public function test_reused_vmid_cannot_contribute_a_half_hour_straddling_creation(): void
    {
        $this->server->forceFill(['provisioned_at' => null])->save();
        $start = now()->startOfHour();
        $this->proxmox->vms[100]['config']['description'] = 'Server '.$this->server->uuid;
        $this->proxmox->rrd[100] = [
            ['time' => $start->copy()->addMinutes(30)->getTimestamp(), 'cpu' => 0.98],
            ['time' => $start->copy()->addHour()->getTimestamp(), 'cpu' => 0.99],
            ['time' => $start->copy()->addMinutes(90)->getTimestamp(), 'cpu' => 0.15],
        ];
        DB::table('usage_interruptions')->insert([
            'server_id' => $this->server->id, 'cluster_id' => $this->server->cluster_id, 'node_id' => $this->server->node_id,
            'vmid' => 100, 'memory_mib' => 1024, 'slot' => $start, 'ends_at' => $start->copy()->addHours(2), 'reason' => 'paused',
        ]);
        $this->travel(3)->days();
        app()->call([new RecoverUsage($this->server->id), 'handle']);
        $this->assertDatabaseMissing('usage_rollups', ['resolution' => 'hour', 'starts_at' => $start]);
        $this->assertSame(15.0, $this->rollup('hour', '2026-10-15 12:00:00')->cpu_percent);
    }

    public function test_the_server_page_asks_for_a_range()
    {
        $admin = User::factory()->withTwoFactor()->create();
        $this->collect();

        $this->actingAs($admin)->getJson(route('admin.servers.usage', ['server' => $this->server, 'range' => 'week']))
            ->assertOk()
            ->assertJsonPath('range', 'week')
            ->assertJsonPath('interval_seconds', 3600)
            ->assertJsonPath('traffic.interval', 'day')
            ->assertJsonPath('current.quota_bytes', $this->server->traffic_bytes);

        $this->actingAs($admin)->getJson(route('admin.servers.usage', ['server' => $this->server, 'range' => 'decade']))
            ->assertUnprocessable();
    }

    public function test_daily_rollups_weight_each_metric_by_its_valid_sample_count()
    {
        // Hour 1 (10:00): cpu [null, 100], memory [40, 60]
        // Hour 2 (11:00): cpu [0, 0], memory [null, null]
        UsageSample::query()->insert([
            ['server_id' => $this->server->id, 'sampled_at' => '2026-10-15 10:05:00', 'status' => 'running', 'cpu_percent' => null, 'memory_percent' => 40.0, 'net_in_bytes' => 100, 'net_out_bytes' => 50],
            ['server_id' => $this->server->id, 'sampled_at' => '2026-10-15 10:10:00', 'status' => 'running', 'cpu_percent' => 100.0, 'memory_percent' => 60.0, 'net_in_bytes' => 200, 'net_out_bytes' => 50],
            ['server_id' => $this->server->id, 'sampled_at' => '2026-10-15 11:05:00', 'status' => 'running', 'cpu_percent' => 0.0, 'memory_percent' => null, 'net_in_bytes' => 300, 'net_out_bytes' => 100],
            ['server_id' => $this->server->id, 'sampled_at' => '2026-10-15 11:10:00', 'status' => 'running', 'cpu_percent' => 0.0, 'memory_percent' => null, 'net_in_bytes' => 400, 'net_out_bytes' => 100],
        ]);

        app(UsageRollups::class)->roll([$this->server->id], now()->setTime(11, 15));

        $day = $this->rollup(UsageRollup::DAY, '2026-10-15 00:00:00');
        $this->assertSame(4, $day->samples);
        // (100 + 0 + 0) / 3 = 33.3 (not (100*2 + 0*2)/4 = 50.0).
        $this->assertSame(33.3, $day->cpu_percent);
        $this->assertSame(50.0, $day->memory_percent);
        $this->assertSame(3, $day->metric_counts['cpu_percent'] ?? null);
        $this->assertSame(2, $day->metric_counts['memory_percent'] ?? null);
        $this->assertSame(1000, $day->in_bytes);
        $this->assertSame(300, $day->out_bytes);
    }
}
