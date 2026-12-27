<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\ClusterType;
use App\Enums\DriftType;
use App\Enums\NodeStatus;
use App\Models\Cluster;
use App\Models\ContainerArchive;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesProxmox;
use Tests\TestCase;

class ClusterSynchronizerTest extends TestCase
{
    use FakesProxmox, RefreshDatabase;

    public function test_it_preserves_the_last_ha_snapshot_when_the_token_loses_access(): void
    {
        $this->fakeProxmox([
            '*/cluster/ha/status/current' => Http::response(['data' => [
                ['type' => 'master', 'status' => 'pve1 (active)'],
                ['type' => 'service', 'id' => 'service:vm:101', 'node' => 'pve2', 'state' => 'error'],
            ]]),
            '*/cluster/ha/resources' => Http::sequence()
                ->push(['data' => [['sid' => 'vm:101', 'state' => 'started'], ['sid' => 'vm:102'], ['sid' => 'ct:200']]])
                ->push(['data' => null], 403),
        ]);

        $cluster = Cluster::factory()->create();
        $sync = app(ClusterSynchronizer::class);
        $sync->sync($cluster);

        $snapshot = $cluster->refresh()->ha_snapshot;
        $this->assertNotNull($snapshot);
        $this->assertTrue($snapshot['quorate']);
        $this->assertSame('pve1 (active)', $snapshot['manager']);
        $this->assertSame([
            ['sid' => 'vm:101', 'name' => 'customer-vm', 'node' => 'pve1', 'requested' => 'started', 'observed' => 'error'],
            ['sid' => 'vm:102', 'name' => null, 'node' => null, 'requested' => 'started', 'observed' => null],
        ], $snapshot['resources']);

        $sync->sync($cluster);

        $cluster->refresh();
        $this->assertSame($snapshot, $cluster->ha_snapshot);
        $this->assertSame('permission', $cluster->ha_sync_error);
        $this->assertNull($cluster->last_sync_error);
    }

    public function test_a_sync_skips_the_cluster_while_another_sync_of_it_keeps_running(): void
    {
        // The scheduled infra:sync and a SyncCluster job at the same time each recorded
        // the drifts the other had just found, so every drift was listed (and mailed) twice.
        $this->fakeProxmox();
        Sleep::fake(syncWithCarbon: true);
        $cluster = Cluster::factory()->create();
        $other = Cache::lock('cluster-sync:'.$cluster->id, 240);
        $this->assertTrue($other->get());

        $this->assertFalse(app(ClusterSynchronizer::class)->sync($cluster));

        $this->assertNull($cluster->refresh()->last_synced_at);
        Http::assertNothingSent();
        $this->assertFalse(Cache::lock('cluster-sync:'.$cluster->id, 240)->get(), 'the other sync keeps its lock');

        $other->release();
        $this->assertTrue(app(ClusterSynchronizer::class)->sync($cluster));
        $this->assertNotNull($cluster->refresh()->last_synced_at);
        $this->assertTrue(Cache::lock('cluster-sync:'.$cluster->id, 240)->get(), 'the lock is released after the sync');
    }

    public function test_a_failed_sync_releases_the_cluster(): void
    {
        $this->fakeProxmox(['*/version' => Http::response(['data' => null], 500)]);
        $cluster = Cluster::factory()->create();

        try {
            app(ClusterSynchronizer::class)->sync($cluster);
            $this->fail('The sync should have failed.');
        } catch (ProxmoxException) {
        }

        $this->assertTrue(Cache::lock('cluster-sync:'.$cluster->id, 240)->get());
    }

    public function test_it_mirrors_the_cluster_in_the_database()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        $cluster->refresh();
        $this->assertSame(ClusterType::Cluster, $cluster->type);
        $this->assertSame('dc1', $cluster->proxmox_cluster_name);
        $this->assertSame('8.4.1', $cluster->pve_version);
        $this->assertNotNull($cluster->last_synced_at);
        $this->assertNull($cluster->last_sync_error);

        $pve1 = $cluster->nodes()->where('name', 'pve1')->sole();
        $this->assertSame(NodeStatus::Online, $pve1->status);
        $this->assertSame(32, $pve1->cpu_cores);
        $this->assertSame(137438953472, $pve1->memory_bytes);
        $this->assertSame(NodeStatus::Offline, $cluster->nodes()->where('name', 'pve2')->sole()->status);

        $this->assertEqualsCanonicalizing(['local', 'local-lvm', 'ceph-vm'], $pve1->storages()->pluck('name')->all());
        $this->assertTrue($pve1->storages()->where('name', 'ceph-vm')->sole()->is_shared);

        $this->assertEqualsCanonicalizing(['vmbr0', 'vmbr1'], $pve1->bridges()->pluck('name')->all());

        // Only QEMU templates are imported; regular VMs and LXC templates are ignored.
        $this->assertSame([9000], $cluster->proxmoxTemplates()->pluck('vmid')->all());
        // Where its disks are, from its configuration; not the ISO image (docs/adr/0058).
        $this->assertSame(['local-lvm'], $cluster->proxmoxTemplates()->sole()->disk_storages);
    }

    public function test_it_records_that_the_datacenter_firewall_can_stop_spoofing()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        // The fixture enables the firewall and leaves ebtables at its default (on).
        $cluster->refresh();
        $this->assertTrue($cluster->firewall_enabled);
        $this->assertTrue($cluster->firewall_ebtables);
        $this->assertNull($cluster->guestFirewallProblem());
    }

    public function test_it_updates_lxc_archives_independently_for_each_storage(): void
    {
        $local = 'local:vztmpl/debian.tar.zst';
        $secondary = 'secondary:vztmpl/debian.tar.zst';
        $storages = json_decode((string) $this->proxmoxFixture('cluster-resources-storage')->wait()->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $storages[] = [...$storages[0], 'id' => 'storage/pve1/secondary', 'storage' => 'secondary'];
        $this->fakeProxmox([
            '*/cluster/resources?type=storage' => Http::response(['data' => $storages]),
            '*/storage/local/content?content=vztmpl' => Http::sequence()
                ->push(['data' => [['volid' => $local]]])
                ->push(['data' => null], 403)
                ->push(['data' => [['volid' => $local]]]),
            '*/storage/secondary/content?content=vztmpl' => Http::sequence()
                ->push(['data' => [['volid' => $secondary]]])
                ->push(['data' => []])
                ->push(['data' => null]),
        ]);
        $cluster = Cluster::factory()->create();
        $cluster->nodes()->forceCreate(['name' => 'pve1', 'lxc_provisioning_enabled' => true]);
        $sync = app(ClusterSynchronizer::class);

        $sync->sync($cluster);
        $this->assertSame([$local => 'available', $secondary => 'available'], ContainerArchive::query()->orderBy('volume')->pluck('status', 'volume')->all());

        $sync->sync($cluster);
        $this->assertSame([$local => 'unverified', $secondary => 'missing'], ContainerArchive::query()->orderBy('volume')->pluck('status', 'volume')->all());
        $this->assertNull($cluster->fresh()->last_sync_error);

        // A storage Proxmox cannot list leaves a missing archive missing.
        $sync->sync($cluster);
        $this->assertSame([$local => 'available', $secondary => 'missing'], ContainerArchive::query()->orderBy('volume')->pluck('status', 'volume')->all());
    }

    public function test_it_records_that_the_datacenter_firewall_cannot_stop_spoofing()
    {
        $this->fakeProxmox(['*/cluster/firewall/options' => Http::response(['data' => ['ebtables' => 0]])]);
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        // Without "enable" the datacenter firewall is off.
        $cluster->refresh();
        $this->assertFalse($cluster->firewall_enabled);
        $this->assertFalse($cluster->firewall_ebtables);
        $this->assertSame('The datacenter firewall is off, so the anti-spoofing filters of its servers do nothing.', $cluster->guestFirewallProblem());
    }

    public function test_it_reports_drift_after_syncing()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        // A server whose VM is not in the cluster resources.
        $server = Server::factory()->for($cluster->nodes()->where('name', 'pve1')->sole())->create(['vmid' => 4242]);

        app(ClusterSynchronizer::class)->sync($cluster);

        $drift = ServerDrift::query()->sole();
        $this->assertSame(DriftType::MissingVm, $drift->type);
        $this->assertSame($server->id, $drift->server_id);
    }

    public function test_it_detects_standalone_nodes()
    {
        $this->fakeProxmox(['*/cluster/status' => $this->proxmoxFixture('cluster-status-standalone')]);
        $cluster = Cluster::factory()->create();

        app(ClusterSynchronizer::class)->sync($cluster);

        $this->assertSame(ClusterType::Standalone, $cluster->refresh()->type);
        $this->assertNull($cluster->proxmox_cluster_name);
    }

    public function test_it_keeps_admin_settings_and_marks_missing_things_instead_of_deleting_them()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        $pve1 = $cluster->nodes()->where('name', 'pve1')->sole();
        $pve1->update(['is_maintenance' => true, 'cpu_overcommit' => 2]);
        $pve1->storages()->where('name', 'local-lvm')->update(['use_for_servers' => true]);
        $ghost = Node::factory()->for($cluster)->create(['name' => 'old-node']);

        app(ClusterSynchronizer::class)->sync($cluster);

        $pve1->refresh();
        $this->assertTrue($pve1->is_maintenance);
        $this->assertSame('2.00', $pve1->cpu_overcommit);
        $this->assertTrue($pve1->storages()->where('name', 'local-lvm')->sole()->use_for_servers);
        $this->assertSame(NodeStatus::Unknown, $ghost->refresh()->status);
    }

    public function test_storages_and_bridges_of_a_node_removed_from_the_cluster_are_not_used()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        $ghost = Node::factory()->for($cluster)->create(['name' => 'old-node']);
        $ghost->storages()->forceCreate(['name' => 'local-lvm', 'type' => 'lvmthin', 'content' => ['images'], 'is_available' => true]);
        $ghost->bridges()->forceCreate(['name' => 'vmbr0', 'is_active' => true, 'cidr' => '192.0.2.21/24']);

        app(ClusterSynchronizer::class)->sync($cluster);

        $this->assertSame(NodeStatus::Unknown, $ghost->refresh()->status);
        $this->assertFalse($ghost->storages()->sole()->is_available);
        $this->assertFalse($ghost->bridges()->sole()->is_active);
        // The nodes Proxmox reports keep theirs.
        $this->assertTrue($cluster->nodes()->where('name', 'pve1')->sole()->bridges()->where('name', 'vmbr0')->sole()->is_active);
    }

    public function test_a_removed_node_comes_back_when_proxmox_reports_it_again()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        $node = Node::factory()->for($cluster)->create(['name' => 'pve1', 'status' => NodeStatus::Unknown, 'is_maintenance' => true]);
        $node->delete();

        app(ClusterSynchronizer::class)->sync($cluster);

        $node->refresh();
        $this->assertNull($node->deleted_at);
        $this->assertSame(NodeStatus::Online, $node->status);
        $this->assertTrue($node->is_maintenance);
        $this->assertSame(1, $cluster->nodes()->where('name', 'pve1')->count());
    }

    public function test_a_removed_node_proxmox_still_lists_as_offline_stays_removed()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        $node = Node::factory()->for($cluster)->create(['name' => 'pve2', 'status' => NodeStatus::Offline]);
        $node->delete();

        app(ClusterSynchronizer::class)->sync($cluster);

        $this->assertSoftDeleted($node);
        $this->assertSame(['pve1'], $cluster->nodes()->pluck('name')->all());
    }

    public function test_an_empty_node_list_fails_the_sync_instead_of_marking_every_node_gone()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        Http::swap(new Factory);
        $this->fakeProxmox(['*/api2/json/nodes' => Http::response(['data' => []])]);

        try {
            app(ClusterSynchronizer::class)->sync($cluster);
            $this->fail('Expected an exception.');
        } catch (ProxmoxException) {
            $this->assertSame('Proxmox listed no nodes.', $cluster->refresh()->last_sync_error);
        }

        $this->assertSame(NodeStatus::Online, $cluster->nodes()->where('name', 'pve1')->sole()->status);
    }

    public function test_a_node_whose_bridges_cannot_be_read_does_not_fail_the_sync()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        Http::swap(new Factory);
        $this->fakeProxmox(['*/api2/json/nodes/pve1/network?type=any_bridge' => Http::response(['data' => null, 'message' => 'no route to host'], 595)]);
        app(ClusterSynchronizer::class)->sync($cluster);

        $cluster->refresh();
        $this->assertNull($cluster->last_sync_error);
        // Its bridges keep their last known state.
        $this->assertTrue($cluster->nodes()->where('name', 'pve1')->sole()->bridges()->where('name', 'vmbr0')->sole()->is_active);
    }

    public function test_storages_that_disappear_are_marked_unavailable()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        Http::swap(new Factory);
        $this->fakeProxmox(['*/cluster/resources?type=storage' => Http::response(['data' => []])]);
        app(ClusterSynchronizer::class)->sync($cluster);

        $storages = $cluster->nodes()->where('name', 'pve1')->sole()->storages;
        $this->assertCount(3, $storages);
        $this->assertTrue($storages->every(fn ($storage) => ! $storage->is_available));
    }

    public function test_a_storage_a_node_cannot_read_keeps_its_last_known_size()
    {
        $row = fn (string $status, int $bytes) => ['storage' => 'nfs-vm', 'node' => 'pve1', 'plugintype' => 'nfs', 'content' => 'images', 'shared' => 1, 'status' => $status, 'disk' => intdiv($bytes, 4), 'maxdisk' => $bytes];
        $this->fakeProxmox(['*/cluster/resources?type=storage' => Http::response(['data' => [$row('available', 4000)]])]);
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);

        Http::swap(new Factory);
        $this->fakeProxmox(['*/cluster/resources?type=storage' => Http::response(['data' => [$row('unknown', 0)]])]);
        app(ClusterSynchronizer::class)->sync($cluster);

        $storage = $cluster->nodes()->where('name', 'pve1')->sole()->storages()->where('name', 'nfs-vm')->sole();
        $this->assertFalse($storage->is_available);
        $this->assertSame(4000, $storage->total_bytes);
        $this->assertSame(1000, $storage->used_bytes);
    }

    public function test_errors_are_recorded_on_the_cluster()
    {
        Http::preventStrayRequests()->fake(['*' => Http::response(['data' => null], 401)]);
        $cluster = Cluster::factory()->create();

        try {
            app(ClusterSynchronizer::class)->sync($cluster);
            $this->fail('Expected an exception.');
        } catch (ProxmoxAuthenticationFailed) {
            $this->assertStringContainsString('rejected the API token', (string) $cluster->refresh()->last_sync_error);
            $this->assertNull($cluster->last_synced_at);
        }
    }

    public function test_the_secret_is_stored_encrypted()
    {
        $cluster = Cluster::factory()->create(['token_secret' => 'super-secret']);

        $raw = \DB::table('clusters')->where('id', $cluster->id)->value('token_secret');

        $this->assertNotSame('super-secret', $raw);
        $this->assertSame('super-secret', $cluster->refresh()->token_secret);
        $this->assertArrayNotHasKey('token_secret', $cluster->toArray());
    }

    public function test_an_answer_listing_no_guest_keeps_the_templates_and_their_os_templates()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        app(ClusterSynchronizer::class)->sync($cluster);
        $template = $cluster->proxmoxTemplates()->sole();

        Http::swap(new Factory);
        $this->fakeProxmox(['*/api2/json/cluster/resources?type=vm' => Http::response(['data' => []])]);
        app(ClusterSynchronizer::class)->sync($cluster);

        $this->assertModelExists($template);
    }
}
