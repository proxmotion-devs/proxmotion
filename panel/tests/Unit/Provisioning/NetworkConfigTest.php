<?php

declare(strict_types=1);

namespace Tests\Unit\Provisioning;

use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Server;
use App\Provisioning\Network\NetworkConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NetworkConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_net0_preserves_existing_nic_model_and_custom_options(): void
    {
        $location = Location::factory()->create();
        $pool = IpPool::factory()->for($location)->create([
            'version' => IpVersion::V4,
            'network' => '203.0.113.0/29',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr1',
            'vlan_tag' => 200,
            'network_model' => NetworkModel::Bridged,
        ]);
        $server = Server::factory()->create([
            'location_id' => $location->id,
            'network_model' => NetworkModel::Bridged,
            'port_speed_mbps' => 1000,
        ]);
        IpAddress::query()->forceCreate([
            'ip_pool_id' => $pool->id,
            'server_id' => $server->id,
            'address' => '203.0.113.2',
            'is_primary' => true,
        ]);

        $params = app(NetworkConfig::class)->proxmoxParams(
            $server,
            'e1000=AA:BB:CC:DD:EE:FF,bridge=vmbr0,mtu=9000,queues=4,trunks=10;20,link_down=1',
        );

        $this->assertSame(
            'e1000=AA:BB:CC:DD:EE:FF,bridge=vmbr1,firewall=1,tag=200,rate=125,mtu=9000,queues=4,link_down=1',
            $params['net0'],
        );
    }

    public function test_net0_handles_reordered_model_and_strips_macaddr_and_trunks(): void
    {
        $location = Location::factory()->create();
        $pool = IpPool::factory()->for($location)->create([
            'version' => IpVersion::V4,
            'network' => '203.0.113.0/29',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr1',
            'vlan_tag' => 200,
            'network_model' => NetworkModel::Bridged,
        ]);
        $server = Server::factory()->create([
            'location_id' => $location->id,
            'network_model' => NetworkModel::Bridged,
            'port_speed_mbps' => null,
        ]);
        IpAddress::query()->forceCreate([
            'ip_pool_id' => $pool->id,
            'server_id' => $server->id,
            'address' => '203.0.113.2',
            'mac_address' => '02:00:00:11:22:33',
            'is_primary' => true,
        ]);

        $params = app(NetworkConfig::class)->proxmoxParams(
            $server,
            'bridge=vmbr0,macaddr=AA:BB:CC:DD:EE:FF,e1000=AA:BB:CC:DD:EE:FF,trunks=10;20,mtu=1500',
        );

        $this->assertSame(
            'e1000=02:00:00:11:22:33,bridge=vmbr1,firewall=1,tag=200,mtu=1500',
            $params['net0'],
        );
        $this->assertSame('aa:bb:cc:dd:ee:ff', app(NetworkConfig::class)->macAddress([
            'net0' => 'bridge=vmbr0,macaddr=AA:BB:CC:DD:EE:FF',
        ]));

        $canonicalParams = app(NetworkConfig::class)->proxmoxParams(
            $server,
            'model=e1000,macaddr=AA:BB:CC:DD:EE:FF,bridge=vmbr0,mtu=1500',
        );
        $this->assertSame(
            'e1000=02:00:00:11:22:33,bridge=vmbr1,firewall=1,tag=200,mtu=1500',
            $canonicalParams['net0'],
        );
    }

    public function test_net0_defaults_to_virtio_when_no_current_net0_is_given(): void
    {
        $location = Location::factory()->create();
        $pool = IpPool::factory()->for($location)->create([
            'version' => IpVersion::V4,
            'network' => '203.0.113.0/29',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'vlan_tag' => null,
            'network_model' => NetworkModel::Bridged,
        ]);
        $server = Server::factory()->create([
            'location_id' => $location->id,
            'network_model' => NetworkModel::Bridged,
            'port_speed_mbps' => null,
        ]);
        IpAddress::query()->forceCreate([
            'ip_pool_id' => $pool->id,
            'server_id' => $server->id,
            'address' => '203.0.113.2',
            'mac_address' => '02:00:00:11:22:33',
            'is_primary' => true,
        ]);

        $params = app(NetworkConfig::class)->proxmoxParams($server, null);

        $this->assertSame('virtio=02:00:00:11:22:33,bridge=vmbr0,firewall=1', $params['net0']);
    }

    public function test_a_legacy_single_card_keeps_the_exact_proxmox_parameters(): void
    {
        $pool = IpPool::factory()->create(['network' => '203.0.113.0/29', 'gateway' => '203.0.113.1', 'nameservers' => ['192.0.2.53'], 'bridge' => 'vmbr0', 'vlan_tag' => null]);
        $server = Server::factory()->create(['network_model' => NetworkModel::Bridged, 'port_speed_mbps' => 1000, 'network_cards' => null, 'mac_address' => null]);
        IpAddress::query()->forceCreate(['ip_pool_id' => $pool->id, 'server_id' => $server->id, 'address' => '203.0.113.2', 'is_primary' => true]);
        IpAddress::query()->forceCreate(['ip_pool_id' => $pool->id, 'server_id' => $server->id, 'address' => '203.0.113.3']);
        $this->assertSame([
            'net0' => 'virtio=BC:24:11:AA:BB:CC,bridge=vmbr0,firewall=1,rate=125',
            'ipconfig0' => 'ip=203.0.113.2/29,gw=203.0.113.1',
            'nameserver' => '192.0.2.53',
        ], app(NetworkConfig::class)->proxmoxParams($server, 'virtio=BC:24:11:AA:BB:CC,bridge=vmbr0'));
    }
}
