<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Domain\Dashboard\Attention;
use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\IpVersion;
use App\Enums\StorageHealth;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\NodeDisk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

/**
 * The alerts of the header's bell and the dashboard's banner (docs/adr/0059 §5).
 */
class AlertsTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    private Cluster $cluster;

    private User $admin;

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
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function alerts(): array
    {
        return collect(app(Attention::class)->items($this->admin))->keyBy('key')->all();
    }

    public function test_an_offline_node_is_critical_and_links_its_page(): void
    {
        $alert = $this->alerts()['nodes-offline'];

        $this->assertSame('critical', $alert['level']);
        $this->assertSame(1, $alert['count']);
        $this->assertSame(['name' => 'pve2', 'detail' => 'offline', 'href' => route('admin.nodes.show', $this->cluster->nodes()->where('name', 'pve2')->sole())], $alert['subjects'][0]);
    }

    public function test_nodes_at_the_memory_alert_level_are_named(): void
    {
        // pve1 uses 64 of 128 GiB.
        config(['proxmotion.monitoring.memory_percent' => 51]);
        $this->assertArrayNotHasKey('memory', $this->alerts());

        config(['proxmotion.monitoring.memory_percent' => 50]);
        $alert = $this->alerts()['memory'];
        $this->assertSame('warning', $alert['level']);
        $this->assertSame('pve1', $alert['subjects'][0]['name']);
        $this->assertSame('50%', $alert['subjects'][0]['detail']);
    }

    public function test_the_ipv4_addresses_alert_at_their_level(): void
    {
        $pool = IpPool::factory()->create(['version' => IpVersion::V4]);
        foreach (range(10, 19) as $last) {
            $address = $pool->addresses()->create(['address' => "192.0.2.{$last}"]);
            $address->forceFill(['is_reserved' => $last < 19])->save();
        }

        $this->assertSame(90, $this->alerts()['ip-pool']['value']);

        config(['proxmotion.monitoring.ip_pool_percent' => 95]);
        $this->assertArrayNotHasKey('ip-pool', $this->alerts());
    }

    public function test_a_critical_disk_makes_the_storage_alert_critical(): void
    {
        $node = $this->cluster->nodes()->where('name', 'pve1')->sole();
        $storage = $node->storages()->firstOrFail();
        $storage->forceFill(['health' => StorageHealth::Warning])->save();
        $this->assertSame('warning', $this->alerts()['storage']['level']);

        (new NodeDisk)->forceFill(['node_id' => $node->id, 'devpath' => '/dev/sda', 'health' => StorageHealth::Critical])->save();
        $alert = $this->alerts()['storage'];

        $this->assertSame('critical', $alert['level']);
        $this->assertSame(2, $alert['count']);
        $this->assertSame('/dev/sda · pve1', $alert['subjects'][1]['name']);
    }

    public function test_the_alerts_come_most_urgent_first(): void
    {
        $order = array_keys($this->alerts());

        $this->assertSame(array_values(array_intersect(Attention::ITEMS, $order)), $order);
    }
}
