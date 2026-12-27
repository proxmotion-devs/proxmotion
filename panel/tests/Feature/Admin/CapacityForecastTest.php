<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Capacity\CapacityForecasts;
use App\Domain\Capacity\Forecast;
use App\Domain\Dashboard\Attention;
use App\Domain\Networking\GenerateIpAddresses;
use App\Enums\CapacityResource;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Models\CapacitySample;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Package;
use App\Models\PlacementGroup;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\ServerSpec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;

/** Sellable capacity, the daily history and the forecast (docs/adr/0094). */
class CapacityForecastTest extends AdminTestCase
{
    use BuildsInfrastructure;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-15 12:00:00');
        $this->buildInfrastructure();
        // Room for more than the /29 has addresses, so each test chooses what runs out.
        $this->node->update(['cpu_overcommit' => 1]);
        $this->storage->forceFill(['total_bytes' => 1000 * 1024 ** 3])->save();
    }

    /** @return array<string, mixed> */
    private function table(string $report, string $key, array $filters = []): array
    {
        $found = [];
        $this->get(route('admin.reports.show', [$report, ...$filters]))->assertOk()
            ->assertInertia(function (Assert $page) use (&$found, $key) {
                $found = collect($page->toArray()['props']['tables'])->firstWhere('key', $key);
            });

        return $found;
    }

    private function freeAddresses(): int
    {
        return $this->ipv4Pool->addresses()->whereNull('server_id')->where('is_reserved', false)->count();
    }

    private function pool(int $prefix, string $network = '198.51.100.0'): void
    {
        $this->ipv4Pool->update(['is_active' => false]);
        $pool = IpPool::factory()->for($this->location)->create(['network' => "{$network}/{$prefix}", 'gateway' => null]);
        app(GenerateIpAddresses::class)->handle($pool);
    }

    public function test_the_scarcest_resource_limits_what_can_be_sold(): void
    {
        $row = $this->table('sellable', 'packages')['rows'][0];
        $this->assertSame($this->freeAddresses(), $row['sellable']);
        $this->assertSame('Free IP addresses', $row['limit']);

        $this->pool(24);
        // 64 GiB for 4 GiB each, 16 cores for 2 each, 1000 GiB for 40 GiB each.
        $row = $this->table('sellable', 'nodes')['rows'][0];
        $this->assertSame([8, 16, 25], [$row['fits_cpu'], $row['fits_memory'], $row['fits_disk']]);
        $this->assertSame([8, 'CPU cores'], [$row['sellable'], $row['limit']]);

        $this->node->update(['max_servers' => 3]);
        $this->assertSame([3, 'Max. servers of the node'], array_values(array_intersect_key($this->table('sellable', 'nodes')['rows'][0], ['sellable' => 1, 'limit' => 1])));
    }

    public function test_booked_servers_and_over_commit_count(): void
    {
        $this->pool(24);
        $this->node->update(['cpu_overcommit' => 2]);
        Server::factory()->create(['location_id' => $this->location->id, 'cluster_id' => $this->cluster->id, 'node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'cpu_cores' => 2, 'memory_mib' => 32768, 'disk_mib' => 40960]);

        $row = $this->table('sellable', 'nodes')['rows'][0];
        $this->assertSame([15, 8, 24], [$row['fits_cpu'], $row['fits_memory'], $row['fits_disk']]);
    }

    public function test_nodes_placement_would_pass_over_sell_nothing(): void
    {
        $this->pool(24);
        $limit = fn () => $this->table('sellable', 'nodes')['rows'][0];

        $this->node->update(['is_maintenance' => true]);
        $this->assertSame([0, 'The node is in maintenance'], [$limit()['sellable'], $limit()['limit']]);
        $this->node->update(['is_maintenance' => false]);
        $this->node->forceFill(['status' => NodeStatus::Offline])->save();
        $this->assertSame('The node is not online', $limit()['limit']);
        $this->node->forceFill(['status' => NodeStatus::Online])->save();
        $this->osTemplate->update(['is_active' => false]);
        $this->assertSame('No OS template the package may use', $limit()['limit']);
        $this->osTemplate->update(['is_active' => true]);
        $this->package->update(['network_models' => [NetworkModel::Routed]]);
        $this->assertSame('No IP pool on a bridge of the node', $limit()['limit']);
    }

    public function test_what_nodes_share_counts_once(): void
    {
        $this->pool(24);
        $second = $this->addNode('pve2');
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $second->id, 'vmid' => 9001, 'name' => 'ubuntu-2404-cloudinit',
        ]));
        // One shared storage of 200 GiB takes 5 servers of 40 GiB, on whichever node.
        foreach ([$this->node, $second] as $node) {
            $node->storages()->update(['use_for_servers' => false]);
            $node->storages()->forceCreate(['name' => 'ceph', 'type' => 'rbd', 'content' => ['images'], 'is_shared' => true, 'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 200 * 1024 ** 3, 'used_bytes' => 0]);
        }

        $this->assertSame([5, 5], array_column($this->table('sellable', 'nodes')['rows'], 'sellable'));
        $total = $this->table('sellable', 'packages')['rows'][0];
        $this->assertSame([5, 'Storage'], [$total['sellable'], $total['limit']]);

        $second->update(['cpu_overcommit' => 1]);
        // Without disks in the way the two nodes add up, and share their addresses.
        DB::table('storages')->where('name', 'ceph')->update(['total_bytes' => 4000 * 1024 ** 3]);
        $this->assertSame(16, $this->table('sellable', 'packages')['rows'][0]['sellable']);
    }

    public function test_a_package_stays_in_its_placement_groups(): void
    {
        $this->pool(24);
        $second = $this->addNode('pve2');
        $group = PlacementGroup::factory()->for($this->location)->create(['name' => 'Fast']);
        $group->nodes()->attach($this->node);
        $this->package->placementGroups()->attach($group);

        $this->assertSame(['pve1'], array_column($this->table('sellable', 'nodes')['rows'], 'node'));
        $this->assertNotNull($second);

        // Only groups of another location: nothing here.
        $this->package->placementGroups()->sync([PlacementGroup::factory()->for(Location::factory())->create()->id]);
        $rows = $this->table('sellable', 'packages', ['location' => $this->location->uuid])['rows'];
        $this->assertSame([0, 'No node takes this package'], [$rows[0]['sellable'], $rows[0]['limit']]);
    }

    public function test_the_calculator_agrees_with_placement(): void
    {
        $this->pool(24);
        $spec = ServerSpec::fromPackage($this->package);
        $expected = $this->table('sellable', 'packages')['rows'][0]['sellable'];
        $placed = 0;

        try {
            while ($placed < 100) {
                $placement = app(NodePlacer::class)->place($this->location, $spec, $this->osTemplate, 'vmbr0');
                Server::factory()->create(['location_id' => $this->location->id, 'cluster_id' => $this->cluster->id, 'node_id' => $placement->node->id, 'storage_id' => $placement->storage->id, 'cpu_cores' => 2, 'memory_mib' => 4096, 'disk_mib' => 40960]);
                $placed++;
            }
        } catch (ProvisioningException) {
        }

        $this->assertSame($expected, $placed);
    }

    public function test_the_history_keeps_one_sample_a_day(): void
    {
        $this->artisan('capacity:record')->assertSuccessful();
        $first = CapacitySample::query()->where('resource', CapacityResource::Memory)->sole();
        $this->assertSame([0.0, 65536.0, '2026-10-15'], [$first->used, $first->capacity, $first->day->toDateString()]);

        Server::factory()->create(['location_id' => $this->location->id, 'cluster_id' => $this->cluster->id, 'node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'cpu_cores' => 2, 'memory_mib' => 4096, 'disk_mib' => 40960]);
        $this->artisan('capacity:record')->assertSuccessful();
        $this->assertSame(4096.0, CapacitySample::query()->where('resource', CapacityResource::Memory)->sole()->used);
        $this->assertSame(40960.0, CapacitySample::query()->where('resource', CapacityResource::DiskBooked)->sole()->used);

        // An offline node leaves a gap.
        Carbon::setTestNow('2026-10-16 12:00:00');
        $this->node->forceFill(['status' => NodeStatus::Offline])->save();
        $this->artisan('capacity:record')->assertSuccessful();
        $this->assertSame(1, CapacitySample::query()->where('resource', CapacityResource::Memory)->count());
        $this->assertSame(2, CapacitySample::query()->where('resource', CapacityResource::Addresses)->count());
    }

    public function test_a_forecast_needs_enough_days_and_names_its_confidence(): void
    {
        $line = fn (int $days, float $perDay, float $start = 100) => array_map(fn (int $day) => ['day' => $day, 'used' => $start + $day * $perDay, 'capacity' => 1000.0], range(0, $days - 1));
        $of = fn (array $points) => Forecast::of(CapacityResource::Memory, 1, $points);

        $this->assertSame(['insufficient', null, null], [$of($line(10, 5))->state, $of($line(10, 5))->daysLeft, $of($line(10, 5))->confidence]);

        $growing = $of($line(61, 5));
        $this->assertSame(['growing', 'high', 120], [$growing->state, $growing->confidence, $growing->daysLeft]);
        $this->assertEqualsWithDelta(150, $growing->perMonth, 0.001);
        $this->assertSame('medium', $of($line(40, 5))->confidence);
        $this->assertSame('low', $of($line(20, 5))->confidence);

        $this->assertSame('steady', $of($line(61, 0))->state);
        $this->assertSame('steady', $of($line(61, -2, 500))->state);
        $this->assertSame('full', $of($line(61, 5, 900))->state);
        // Growing, but beyond the two years a line says anything about.
        $slow = $of($line(61, 0.5));
        $this->assertSame(['growing', null], [$slow->state, $slow->daysLeft]);

        // Values that jump about carry little confidence.
        $noisy = $line(61, 0.2);
        foreach ($noisy as $i => $point) {
            $noisy[$i]['used'] += $i % 2 === 0 ? 300 : 0;
        }
        $this->assertSame('low', $of($noisy)->confidence);
    }

    public function test_the_forecast_report_and_alert(): void
    {
        for ($i = 0; $i <= 60; $i++) {
            DB::table('capacity_samples')->insert(['day' => now()->subDays(60 - $i)->toDateString(), 'resource' => 'memory', 'subject_id' => $this->node->id, 'used' => 30000 + $i * 500, 'capacity' => 65536]);
        }

        $row = $this->table('forecast', 'memory')['rows'][0];
        $this->assertSame(['pve1', 'About 12 days', '2026-10-27', 'High', 61], [$row['name'], $row['outlook'], $row['full_on'], $row['confidence'], $row['days_measured']]);

        $alert = fn () => collect(app(Attention::class)->items($this->admin))->firstWhere('key', 'forecast');
        $this->assertSame('pve1 · Memory booked', $alert()['subjects'][0]['name']);
        config(['proxmotion.monitoring.forecast_days' => 10]);
        $this->assertNull($alert());

        // What has not been measured for a week is not forecast.
        Carbon::setTestNow('2026-10-25 12:00:00');
        CapacityForecasts::forget();
        $this->assertSame([], $this->table('forecast', 'memory')['rows']);
    }

    public function test_the_queries_do_not_grow_with_the_packages(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->table('sellable', 'packages');

            return count(DB::getQueryLog());
        };
        $before = $count();
        Package::factory()->count(20)->create(['network_models' => [NetworkModel::Bridged]]);

        $this->assertLessThanOrEqual($before + 2, $count());
    }
}
