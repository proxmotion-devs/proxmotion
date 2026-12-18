<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\NetworkModel;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\DnsProvider;
use App\Models\FirewallRuleset;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\Package;
use App\Models\Storage;

class InfrastructureAuditLogTest extends AdminTestCase
{
    public function test_dns_provider_crud_is_audited_without_leaking_api_key(): void
    {
        $secret = 'pdns-super-secret-key-999';

        $this->post(route('admin.dns-providers.store'), [
            'name' => 'Primary PowerDNS',
            'driver' => 'powerdns',
            'api_url' => 'https://pdns.example.test',
            'server_id' => 'localhost',
            'api_key' => $secret,
        ])->assertRedirect();

        $provider = DnsProvider::query()->where('name', 'Primary PowerDNS')->firstOrFail();

        $this->put(route('admin.dns-providers.update', $provider), [
            'name' => 'Renamed PowerDNS',
            'driver' => 'powerdns',
            'api_url' => 'https://pdns.example.test',
            'server_id' => 'localhost',
            'api_key' => '',
        ])->assertRedirect();

        $this->delete(route('admin.dns-providers.destroy', $provider))->assertRedirect();

        $logs = AuditLog::query()
            ->whereIn('action', ['dns_provider.created', 'dns_provider.updated', 'dns_provider.deleted'])
            ->get();

        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertSame($this->admin->id, $log->user_id);
            $this->assertStringNotContainsString($secret, json_encode($log->properties, JSON_THROW_ON_ERROR));
        }
    }

    public function test_locations_ip_pools_and_addresses_are_audited(): void
    {
        $this->post(route('admin.locations.store'), [
            'name' => 'Istanbul',
            'code' => 'ist1',
            'country' => 'TR',
        ])->assertRedirect();

        $location = Location::query()->where('code', 'ist1')->firstOrFail();

        $this->put(route('admin.locations.update', $location), [
            'name' => 'Istanbul TR',
            'code' => 'ist1',
            'country' => 'TR',
        ])->assertRedirect();

        $this->post(route('admin.ip-pools.store'), [
            'location' => $location->uuid,
            'name' => 'Public v4',
            'version' => 4,
            'network_model' => NetworkModel::Bridged->value,
            'network' => '203.0.113.0/29',
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'nameservers' => ['1.1.1.1'],
            'is_active' => true,
            'add_mode' => 'none',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $pool = IpPool::query()->where('name', 'Public v4')->firstOrFail();

        $this->put(route('admin.ip-pools.update', $pool), [
            'name' => 'Public v4 Updated',
            'network_model' => NetworkModel::Bridged->value,
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'nameservers' => ['1.1.1.1'],
            'is_active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('admin.ip-addresses.store', $pool), [
            'addresses' => "203.0.113.2\n203.0.113.3",
        ])->assertRedirect();

        $address = IpAddress::query()->where('address', '203.0.113.2')->firstOrFail();

        $this->patch(route('admin.ip-addresses.update', $address), [
            'is_reserved' => true,
            'notes' => 'Reserved',
        ])->assertRedirect();

        $this->post(route('admin.ip-addresses.bulk', $pool), [
            'action' => 'unreserve',
            'ids' => [$address->id],
        ])->assertRedirect();

        $this->post(route('admin.ip-addresses.keep-only', $pool), [
            'addresses' => '203.0.113.2',
        ])->assertRedirect();

        $this->delete(route('admin.ip-addresses.destroy', $address))->assertRedirect();
        $this->delete(route('admin.ip-pools.destroy', $pool))->assertRedirect();
        $this->delete(route('admin.locations.destroy', $location))->assertRedirect();

        foreach ([
            'location.created',
            'location.updated',
            'location.deleted',
            'ip_pool.created',
            'ip_pool.updated',
            'ip_pool.deleted',
            'ip_address.added',
            'ip_address.updated',
            'ip_address.bulk_updated',
            'ip_address.kept_only',
            'ip_address.deleted',
        ] as $action) {
            $this->assertTrue(
                AuditLog::query()->where('action', $action)->where('user_id', $this->admin->id)->exists(),
                "Expected audit log for {$action}",
            );
        }
    }

    public function test_firewall_rulesets_packages_nodes_and_storages_are_audited(): void
    {
        $this->post(route('admin.firewall-rulesets.store'), [
            'name' => 'Web Only',
            'default_policy' => 'drop',
            'is_active' => true,
            'rules' => [
                ['action' => 'accept', 'protocol' => 'tcp', 'port' => '443', 'source' => null, 'comment' => 'HTTPS'],
            ],
        ])->assertRedirect();

        $ruleset = FirewallRuleset::query()->where('name', 'Web Only')->firstOrFail();

        $this->put(route('admin.firewall-rulesets.update', $ruleset), [
            'name' => 'Web Only Updated',
            'default_policy' => 'drop',
            'is_active' => true,
            'rules' => [
                ['action' => 'accept', 'protocol' => 'tcp', 'port' => '443', 'source' => null, 'comment' => 'HTTPS'],
            ],
        ])->assertRedirect();

        $this->delete(route('admin.firewall-rulesets.destroy', $ruleset))->assertRedirect();

        $this->post(route('admin.packages.store'), [
            'name' => 'Starter 2G',
            'cpu_cores' => 2,
            'memory_mib' => 2048,
            'disk_gib' => 20,
            'ipv4_count' => 1,
            'ipv6_count' => 0,
            'network_models' => [NetworkModel::Bridged->value],
            'backup_slots' => 1,
            'snapshot_slots' => 1,
            'is_active' => true,
            'sort_order' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $package = Package::query()->where('name', 'Starter 2G')->firstOrFail();

        $this->put(route('admin.packages.update', $package), [
            'name' => 'Starter 2G Updated',
            'cpu_cores' => 2,
            'memory_mib' => 2048,
            'disk_gib' => 20,
            'ipv4_count' => 1,
            'ipv6_count' => 0,
            'network_models' => [NetworkModel::Bridged->value],
            'backup_slots' => 1,
            'snapshot_slots' => 1,
            'is_active' => true,
            'sort_order' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->delete(route('admin.packages.destroy', $package))->assertRedirect();

        $location = Location::factory()->create();
        $cluster = Cluster::factory()->for($location)->create();
        $node = Node::factory()->for($cluster)->create();
        $storage = Storage::query()->forceCreate([
            'node_id' => $node->id,
            'name' => 'local-lvm',
            'type' => 'lvmthin',
            'content' => ['images', 'backup'],
            'is_shared' => false,
            'is_available' => true,
            'use_for_servers' => false,
            'use_for_backups' => false,
        ]);

        $this->patch(route('admin.nodes.update', $node), [
            'is_maintenance' => true,
            'cpu_overcommit' => 4,
            'memory_overcommit' => 1,
            'disk_overcommit' => 1,
        ])->assertRedirect();

        $this->patch(route('admin.storages.update', $storage), [
            'use_for_servers' => true,
        ])->assertRedirect();

        foreach ([
            'firewall_ruleset.created',
            'firewall_ruleset.updated',
            'firewall_ruleset.deleted',
            'package.created',
            'package.updated',
            'package.deleted',
            'node.updated',
            'storage.updated',
        ] as $action) {
            $this->assertTrue(
                AuditLog::query()->where('action', $action)->where('user_id', $this->admin->id)->exists(),
                "Expected audit log for {$action}",
            );
        }
    }
}
