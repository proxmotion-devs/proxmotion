<?php

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\NodeNotRemovable;
use App\Domain\Infrastructure\NodeRemover;
use App\Enums\NodeStatus;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\ServerMove;

/**
 * Removing nodes Proxmox no longer reports from the panel (docs/adr/0057).
 */
class NodeRemovalTest extends AdminTestCase
{
    private function goneNode(?Location $location = null): Node
    {
        $node = Node::factory()
            ->for(Cluster::factory()->for($location ?? Location::factory()))
            ->create(['name' => 'old-node', 'status' => NodeStatus::Unknown]);
        $node->bridges()->forceCreate(['name' => 'vmbr0', 'is_active' => false, 'cidr' => '203.0.113.11/24']);

        return $node;
    }

    public function test_an_online_node_cannot_be_removed()
    {
        $node = Node::factory()->create(['status' => NodeStatus::Online]);

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertNotSoftDeleted($node);
        $this->assertFalse(AuditLog::query()->where('action', 'node.removed')->exists());
    }

    public function test_an_offline_node_is_removed_alone_and_listed_as_history()
    {
        $node = $this->goneNode();
        $node->forceFill(['status' => NodeStatus::Offline])->save();
        $other = Node::factory()->for($node->cluster)->create(['name' => 'pve1']);
        Server::factory()->for($node)->create(['status' => ServerStatus::Terminated]);

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertSoftDeleted($node);
        $this->assertNotSoftDeleted($other);
        $this->assertNotSoftDeleted($node->cluster);
        $this->get(route('admin.clusters.index'))->assertInertia(fn ($page) => $page
            ->has('clusters', 1)
            ->has('removedNodes', 1)
            ->where('removedNodes.0.name', 'old-node')
            ->where('removedNodes.0.cluster_removed', false)
            ->where('removedNodes.0.servers', 1));
    }

    public function test_a_node_with_servers_left_on_it_cannot_be_removed()
    {
        $node = $this->goneNode();
        Server::factory()->for($node)->create(['status' => ServerStatus::Active]);

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertNotSoftDeleted($node);
    }

    public function test_a_failed_move_still_settling_keeps_its_node()
    {
        $node = $this->goneNode();
        $server = Server::factory()->create(['status' => ServerStatus::Active]);
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $server->id,
            'kind' => ServerMoveKind::Cluster,
            'status' => ServerMoveStatus::Failed,
            'source_location_id' => $server->location_id,
            'source_cluster_id' => $server->cluster_id,
            'source_node_id' => $server->node_id,
            'source_vmid' => $server->vmid,
            'target_location_id' => $node->cluster->location_id,
            'target_cluster_id' => $node->cluster_id,
            'target_node_id' => $node->id,
            'target_vmid' => 500,
            // Proxmox may still be copying the VM there.
            'settling_at' => now(),
        ])->save();

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();
        $this->assertNotSoftDeleted($node);

        $move->forceFill(['settling_at' => null])->save();
        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();
        $this->assertSoftDeleted($node);
    }

    private function templateOn(Node $node): ProxmoxTemplate
    {
        $node->storages()->forceCreate(['name' => 'local-lvm', 'type' => 'lvmthin', 'content' => ['images'], 'is_shared' => false]);

        return ProxmoxTemplate::query()->forceCreate([
            'cluster_id' => $node->cluster_id,
            'node_id' => $node->id,
            'vmid' => 9000,
            'name' => 'debian-13',
            'disk_storages' => ['local-lvm'],
        ]);
    }

    public function test_a_removed_nodes_templates_go_with_it_and_the_pages_still_open()
    {
        $node = $this->goneNode();
        $template = $this->templateOn($node);

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertSoftDeleted($node);
        $this->assertModelMissing($template);
        $this->get(route('admin.os-templates.index'))->assertOk();
        $this->get(route('admin.clusters.show', $node->cluster))->assertOk();
    }

    public function test_a_template_left_on_a_removed_node_breaks_nothing()
    {
        // Removed before its templates were deleted with it.
        $node = $this->goneNode();
        $template = $this->templateOn($node);
        $node->delete();

        $template = ProxmoxTemplate::query()->findOrFail($template->id);
        $this->assertTrue($template->node?->is($node));
        $this->assertFalse($template->onSharedStorage());
        $this->get(route('admin.os-templates.index'))->assertOk();
        $this->get(route('admin.clusters.show', $node->cluster))->assertOk();
    }

    public function test_templates_left_on_removed_nodes_are_deleted_by_the_upgrade()
    {
        $node = $this->goneNode();
        $template = $this->templateOn($node);
        $node->delete();
        $kept = $this->templateOn(Node::factory()->create());

        (require database_path('migrations/2026_12_27_000001_delete_templates_of_removed_nodes.php'))->up();

        $this->assertModelMissing($template);
        $this->assertModelExists($kept);
    }

    public function test_a_removed_nodes_address_leaves_the_api_hosts()
    {
        $node = $this->goneNode();
        $node->forceFill(['address' => '2001:db8::1', 'api_host' => 'old.example.com'])->save();
        $other = Node::factory()->for($node->cluster)->create();
        $other->forceFill(['address' => '203.0.113.12'])->save();
        $node->cluster->update(['hosts' => ['203.0.113.11', '2001:DB8:0::1', 'OLD.example.com', '203.0.113.12', 'pve.example.com']]);

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertSame(['203.0.113.12', 'pve.example.com'], $node->cluster->refresh()->hosts);
        $this->assertSame(['203.0.113.11', '2001:DB8:0::1', 'OLD.example.com'], AuditLog::query()->where('action', 'node.removed')->sole()->properties['api_hosts']);
    }

    public function test_the_last_api_host_and_an_address_another_node_has_stay()
    {
        $node = $this->goneNode();
        $node->cluster->update(['hosts' => ['203.0.113.11']]);
        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();
        $this->assertSame(['203.0.113.11'], $node->cluster->refresh()->hosts);

        $node = $this->goneNode();
        $other = Node::factory()->for($node->cluster)->create();
        $other->bridges()->forceCreate(['name' => 'vmbr0', 'is_active' => true, 'cidr' => '203.0.113.11/24']);
        $node->cluster->update(['hosts' => ['203.0.113.11', '203.0.113.12']]);
        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();
        $this->assertSame(['203.0.113.11', '203.0.113.12'], $node->cluster->refresh()->hosts);
    }

    public function test_api_hosts_of_nodes_removed_before_are_dropped_by_the_upgrade()
    {
        $node = $this->goneNode();
        $node->forceFill(['address' => '203.0.113.11'])->save();
        $node->cluster->update(['hosts' => ['203.0.113.11', '203.0.113.12']]);
        $node->delete();
        $alone = $this->goneNode();
        $alone->forceFill(['address' => '203.0.113.21'])->save();
        $alone->cluster->update(['hosts' => ['203.0.113.21']]);
        $alone->delete();

        (require database_path('migrations/2027_02_23_000001_drop_api_hosts_of_removed_nodes.php'))->up();

        $this->assertSame(['203.0.113.12'], $node->cluster->refresh()->hosts);
        $this->assertSame(['203.0.113.21'], $alone->cluster->refresh()->hosts);
    }

    public function test_a_gone_node_is_removed_and_its_terminated_servers_keep_it()
    {
        $location = Location::factory()->create();
        $node = $this->goneNode($location);
        $server = Server::factory()->for($node)->create(['status' => ServerStatus::Terminated]);
        $pool = IpPool::factory()->for($location)->create();
        $address = $pool->addresses()->create(['address' => '203.0.113.11']);
        $address->forceFill(['is_reserved' => true, 'notes' => 'Proxmox node'])->save();

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertSoftDeleted($node);
        $this->assertFalse(Node::query()->whereKey($node->id)->exists());
        $this->assertTrue($server->refresh()->node->is($node));
        $this->assertTrue(AuditLog::query()->where('action', 'node.removed')->where('properties->name', 'old-node')->exists());

        // The sync reserved its address; no other node of the location has it.
        $address->refresh();
        $this->assertFalse($address->is_reserved);
        $this->assertNull($address->notes);
    }

    public function test_an_address_another_node_still_has_stays_reserved()
    {
        $location = Location::factory()->create();
        $node = $this->goneNode($location);
        $other = Node::factory()->for(Cluster::factory()->for($location))->create();
        $other->bridges()->forceCreate(['name' => 'vmbr0', 'is_active' => true, 'cidr' => '203.0.113.11/24']);
        $address = IpPool::factory()->for($location)->create()->addresses()->create(['address' => '203.0.113.11']);
        $address->forceFill(['is_reserved' => true, 'notes' => 'Proxmox node'])->save();

        $this->delete(route('admin.nodes.destroy', $node))->assertRedirect();

        $this->assertSoftDeleted($node);
        $this->assertTrue($address->refresh()->is_reserved);
    }

    public function test_the_cluster_page_offers_removal_only_for_gone_nodes()
    {
        $node = $this->goneNode();
        Node::factory()->for($node->cluster)->create(['name' => 'pve1']);

        $this->get(route('admin.clusters.show', $node->cluster))
            ->assertInertia(fn ($page) => $page
                ->has('nodes', 2)
                ->where('nodes.0.name', 'old-node')
                ->where('nodes.0.status', NodeStatus::Unknown->value));

        $this->delete(route('admin.nodes.destroy', $node));

        $this->get(route('admin.clusters.show', $node->cluster))
            ->assertInertia(fn ($page) => $page->has('nodes', 1)->where('nodes.0.name', 'pve1'));
    }

    public function test_it_rechecks_node_status_inside_the_transaction_against_a_concurrent_sync()
    {
        $node = $this->goneNode();
        $stale = Node::query()->findOrFail($node->id);

        // Simulate a concurrent ClusterSynchronizer::sync() marking the node back online.
        Node::query()->whereKey($node->id)->update(['status' => NodeStatus::Online->value]);

        $this->expectException(NodeNotRemovable::class);

        app(NodeRemover::class)->remove($stale, $this->admin);
    }
}
