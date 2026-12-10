<?php

namespace Tests\Feature\Provisioning;

use App\Enums\NodeStatus;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\ServerMove;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\Placement\Placement;
use App\Provisioning\Placement\PlacementRules;
use App\Provisioning\ServerCreator;
use App\Provisioning\ServerSpec;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class NodePlacerTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
    }

    private function place(): Placement
    {
        return app(NodePlacer::class)->place($this->location, ServerSpec::fromPackage($this->package), $this->osTemplate, 'vmbr0');
    }

    public function test_the_least_used_node_is_chosen()
    {
        $pve2 = $this->addNode('pve2');
        $this->addTemplateOn($pve2, 9001);
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);

        $placement = $this->place();

        $this->assertTrue($placement->node->is($pve2));
        $this->assertSame('local-lvm', $placement->storage->name);
        $this->assertSame(9001, $placement->template?->vmid);
    }

    public function test_a_node_without_the_template_takes_the_clone_on_shared_storage_only()
    {
        // Proxmox refuses a clone to another node's local storage ("can't clone to non-shared storage", PVE 9.3.1).
        $pve2 = $this->addNode('pve2');
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);

        $this->assertTrue($this->place()->node->is($this->node));

        $pve2->storages()->forceCreate([
            'name' => 'ceph', 'type' => 'rbd', 'content' => ['images'], 'is_shared' => true, 'is_available' => true,
            'use_for_servers' => true, 'total_bytes' => 500 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        $placement = $this->place();
        $this->assertTrue($placement->node->is($pve2));
        $this->assertSame('ceph', $placement->storage->name);
        $this->assertSame(9000, $placement->template?->vmid);

        // A template known to be on local storage is cloned to no other node, also not onto shared
        // storage ("can't clone VM to node … (VM uses local storage)", PVE 9.3.1).
        ProxmoxTemplate::query()->where('vmid', 9000)->update(['disk_storages' => json_encode(['local-lvm'])]);
        $this->expectProvisioningError(fn () => $this->placeOn($pve2, 'ceph'), NodePlacer::REMOTE_TEMPLATE);
        $this->assertTrue($this->place()->node->is($this->node));

        // On shared storage it is.
        $this->node->storages()->forceCreate([
            'name' => 'ceph', 'type' => 'rbd', 'content' => ['images'], 'is_shared' => true, 'is_available' => true,
            'use_for_servers' => false, 'total_bytes' => 500 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        ProxmoxTemplate::query()->where('vmid', 9000)->update(['disk_storages' => json_encode(['ceph'])]);
        $this->assertTrue($this->place()->node->is($pve2));
    }

    public function test_when_only_nodes_without_the_template_have_room_placement_says_so()
    {
        $this->addNode('pve2');
        $this->node->update(['max_servers' => 1]);
        Server::factory()->for($this->node)->create(['memory_mib' => 512]);

        $this->expectExceptionMessage(NodePlacer::REMOTE_TEMPLATE_ANYWHERE);

        $this->place();
    }

    public function test_a_chosen_node_without_the_template_needs_shared_storage()
    {
        $pve2 = $this->addNode('pve2');

        $this->expectProvisioningError(fn () => $this->placeOn($pve2), NodePlacer::REMOTE_TEMPLATE);
        $this->expectProvisioningError(fn () => $this->placeOn($pve2, 'local-lvm'), NodePlacer::REMOTE_TEMPLATE);
    }

    private function addTemplateOn(Node $node, int $vmid): void
    {
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $node->cluster_id, 'node_id' => $node->id, 'vmid' => $vmid, 'name' => 'debian-12',
        ]));
    }

    public function test_the_storages_of_the_templates_nodes_are_read_in_one_query()
    {
        foreach (['pve2' => 9001, 'pve3' => 9002, 'pve4' => 9003] as $name => $vmid) {
            $this->addTemplateOn($this->addNode($name), $vmid);
        }

        // Nodes without a template ask each template whether it is on shared storage.
        $this->addNode('pve5');
        $this->addNode('pve6');
        ProxmoxTemplate::query()->update(['disk_storages' => json_encode(['local-lvm'])]);
        $lazy = 0;
        DB::listen(function (QueryExecuted $query) use (&$lazy): void {
            if (preg_match('/from "storages" where "storages"\."node_id" = \?/', $query->sql) === 1) {
                $lazy++;
            }
        });

        $this->place();

        $this->assertSame(0, $lazy, 'No storage query per template.');
    }

    public function test_the_template_on_the_same_node_is_preferred()
    {
        $this->assertSame(9000, $this->place()->template->vmid);
    }

    public function test_offline_and_maintenance_nodes_are_skipped()
    {
        $this->node->update(['is_maintenance' => true]);
        $this->expectNoCapacity();
    }

    public function test_offline_nodes_are_skipped()
    {
        $this->node->forceFill(['status' => NodeStatus::Offline])->save();

        $this->expectException(ProvisioningException::class);
        $this->place();
    }

    public function test_memory_over_commit_is_respected()
    {
        // 64 GiB node, 4 GiB package: 15 servers already booked leave room for one more.
        Server::factory()->count(15)->for($this->node)->create(['memory_mib' => 4096, 'cpu_cores' => 1]);
        $this->place();

        Server::factory()->for($this->node)->create(['memory_mib' => 4096, 'cpu_cores' => 1]);
        $this->expectNoCapacity();
    }

    public function test_terminated_servers_do_not_count()
    {
        Server::factory()->count(16)->for($this->node)->status(ServerStatus::Terminated)->create(['memory_mib' => 4096, 'cpu_cores' => 1]);

        $this->assertTrue($this->place()->node->is($this->node));
    }

    public function test_cpu_over_commit_is_respected()
    {
        $this->node->update(['cpu_overcommit' => 1]);
        Server::factory()->count(8)->for($this->node)->create(['cpu_cores' => 2, 'memory_mib' => 512]);

        $this->expectNoCapacity();
    }

    public function test_max_servers_is_respected()
    {
        $this->node->update(['max_servers' => 1]);
        Server::factory()->for($this->node)->create(['memory_mib' => 512]);

        $this->expectNoCapacity();
    }

    public function test_storage_must_be_enabled_and_have_room()
    {
        $this->storage->update(['use_for_servers' => false]);
        $this->expectNoCapacity();
    }

    public function test_an_incoming_move_books_local_disk_even_when_the_source_storage_is_unknown()
    {
        $source = $this->addNode('source');
        $source->storages()->update(['use_for_servers' => false]);
        $server = Server::factory()->for($source)->create(['storage_id' => null, 'disk_mib' => 480 * 1024]);

        $this->assertTrue($this->place()->storage->is($this->storage));

        ServerMove::query()->forceCreate([
            'server_id' => $server->id,
            'kind' => ServerMoveKind::Node,
            'status' => ServerMoveStatus::Queued,
            'source_location_id' => $this->location->id,
            'source_cluster_id' => $this->cluster->id,
            'source_node_id' => $source->id,
            'source_vmid' => $server->vmid,
            'target_location_id' => $this->location->id,
            'target_cluster_id' => $this->cluster->id,
            'target_node_id' => $this->node->id,
            'target_storage_id' => $this->storage->id,
            'target_vmid' => $server->vmid,
        ]);

        $this->expectNoCapacity();
    }

    public function test_the_bridge_must_exist_on_the_node()
    {
        $this->expectException(ProvisioningException::class);

        app(NodePlacer::class)->place($this->location, ServerSpec::fromPackage($this->package), $this->osTemplate, 'vmbr9');
    }

    public function test_an_os_template_without_a_proxmox_template_cannot_be_placed()
    {
        $this->osTemplate->proxmoxTemplates()->detach();

        $this->expectExceptionMessage('This OS template is not available on any cluster in this location.');

        $this->place();
    }

    public function test_the_least_used_node_of_any_cluster_in_the_location_is_chosen()
    {
        // A second, busier cluster in the same location, e.g. other CPUs.
        $this->cluster = Cluster::factory()->for($this->location)->create();
        $other = $this->addNode('r9-1');
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $other->id, 'vmid' => 9100, 'name' => 'debian-12',
        ]));
        Server::factory()->for($other)->create(['memory_mib' => 32768]);
        $spec = ServerSpec::fromPackage($this->package);
        $placer = app(NodePlacer::class);

        $this->assertTrue($placer->place($this->location, $spec, $this->osTemplate, 'vmbr0')->node->is($this->node));
    }

    public function test_clusters_whose_firewall_cannot_stop_spoofing_are_skipped()
    {
        // A second, busier cluster whose datacenter firewall works; the first one's is off (docs/adr/0033).
        $this->cluster->forceFill(['firewall_enabled' => false, 'firewall_ebtables' => true])->save();
        $this->cluster = Cluster::factory()->for($this->location)->create(['name' => 'second']);
        $this->cluster->forceFill(['firewall_enabled' => true, 'firewall_ebtables' => true])->save();
        $other = $this->addNode('r9-1');
        $this->osTemplate->proxmoxTemplates()->attach(ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $this->cluster->id, 'node_id' => $other->id, 'vmid' => 9100, 'name' => 'debian-12',
        ]));
        Server::factory()->for($other)->create(['memory_mib' => 32768]);

        $this->assertTrue($this->place()->node->is($other));

        $this->cluster->forceFill(['firewall_ebtables' => false])->save();
        $this->expectExceptionMessage('The Proxmox firewall is off on every cluster of this location that has this OS template, so new servers could spoof addresses.');
        $this->place();
    }

    public function test_a_cluster_not_synced_yet_is_not_skipped()
    {
        $this->assertNull($this->cluster->firewall_enabled);

        $this->assertTrue($this->place()->node->is($this->node));
    }

    public function test_a_chosen_node_of_a_cluster_without_ebtables_is_refused()
    {
        $this->cluster->forceFill(['firewall_enabled' => true, 'firewall_ebtables' => false])->save();

        $this->expectExceptionMessage('ebtables is off in the datacenter firewall, so its servers can send ARP replies for any address.');

        $this->placeOn($this->node);
    }

    private function placeOn(Node $node, ?string $storage = null): Placement
    {
        return app(NodePlacer::class)->place($this->location, ServerSpec::fromPackage($this->package), $this->osTemplate, 'vmbr0', new PlacementRules(node: $node, storage: $storage));
    }

    public function test_an_admin_may_choose_the_node_instead_of_the_least_used_one()
    {
        $this->addNode('pve2');
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);

        $this->assertTrue($this->placeOn($this->node)->node->is($this->node));
    }

    public function test_a_chosen_node_may_be_in_maintenance_but_must_be_online()
    {
        $this->node->update(['is_maintenance' => true]);
        $this->assertTrue($this->placeOn($this->node)->node->is($this->node));

        $this->node->forceFill(['status' => NodeStatus::Offline])->save();
        $this->expectExceptionMessage('The chosen node is not online.');
        $this->placeOn($this->node);
    }

    public function test_a_chosen_storage_is_used_even_when_it_is_not_marked_for_servers()
    {
        $nvme = $this->node->storages()->forceCreate([
            'name' => 'nvme', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 100 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        $this->assertSame('local-lvm', $this->placeOn($this->node)->storage->name, 'Without a storage, the one with the most room that is used for servers.');
        $this->assertTrue($this->placeOn($this->node, 'nvme')->storage->is($nvme));
    }

    public function test_a_chosen_storage_must_take_vm_disks_and_have_room()
    {
        $this->node->storages()->forceCreate([
            'name' => 'iso', 'type' => 'dir', 'content' => ['iso'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 100 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        $this->node->storages()->forceCreate([
            'name' => 'small', 'type' => 'lvmthin', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 10 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        foreach (['iso' => 'is not available for VM disks', 'missing' => 'is not available for VM disks', 'small' => 'does not have room'] as $name => $message) {
            try {
                $this->placeOn($this->node, $name);
                $this->fail("Storage {$name} should be refused.");
            } catch (ProvisioningException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_a_chosen_node_must_belong_to_the_location_fit_the_server_and_have_the_bridge()
    {
        $elsewhere = Node::factory()->create();
        $this->expectProvisioningError(fn () => $this->placeOn($elsewhere), 'The chosen node is not in an active cluster of this location.');

        $this->node->update(['max_servers' => 0]);
        $this->expectProvisioningError(fn () => $this->placeOn($this->node), 'The chosen node does not have enough free CPU, memory or server slots for this server.');
        $this->node->update(['max_servers' => null]);

        $this->expectProvisioningError(
            fn () => app(NodePlacer::class)->place($this->location, ServerSpec::fromPackage($this->package), $this->osTemplate, 'vmbr9', new PlacementRules(node: $this->node)),
            'The chosen node does not have the bridge :bridge.',
        );
    }

    public function test_server_creation_uses_the_chosen_node_and_storage()
    {
        $this->addNode('pve2');
        Server::factory()->for($this->node)->create(['memory_mib' => 32768]);
        $this->node->storages()->forceCreate([
            'name' => 'nvme', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 100 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        (new FakeProxmoxCluster)->addTemplate(9000)->install();

        $server = app(ServerCreator::class)->create($this->order(['node' => $this->node, 'storage' => 'nvme']));

        $this->assertTrue($server->node->is($this->node));
        $this->assertSame('nvme', $server->storage?->name);
    }

    private function expectProvisioningError(\Closure $place, string $message): void
    {
        try {
            $place();
            $this->fail("Expected: {$message}");
        } catch (ProvisioningException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function expectNoCapacity(): void
    {
        $this->expectExceptionMessage('No node in this location has enough free capacity for this server.');

        $this->place();
    }
}
