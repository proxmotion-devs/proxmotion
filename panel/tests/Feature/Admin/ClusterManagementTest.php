<?php

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\SyncCluster;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\PlacementGroup;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\FakesProxmox;

class ClusterManagementTest extends AdminTestCase
{
    use FakesProxmox;

    /**
     * @return array<string, mixed>
     */
    private function payload(Location $location, array $overrides = []): array
    {
        return [
            'location' => $location->uuid,
            'name' => 'fra1-cluster',
            'hosts' => ['pve1.example.com', '192.0.2.12'],
            'port' => 8006,
            'token_id' => 'proxmotion@pve!panel',
            'token_secret' => 'a-secret',
            'verify_tls' => true,
            'is_active' => true,
            ...$overrides,
        ];
    }

    public function test_a_cluster_is_saved_after_a_successful_connection_test_and_synced()
    {
        Queue::fake();
        $this->fakeProxmox();
        $location = Location::factory()->create();

        $response = $this->post(route('admin.clusters.store'), $this->payload($location));

        $cluster = Cluster::query()->sole();
        $response->assertRedirect(route('admin.clusters.show', $cluster));
        $this->assertSame(['pve1.example.com', '192.0.2.12'], $cluster->hosts);
        $this->assertSame('a-secret', $cluster->token_secret);
        Queue::assertPushed(SyncCluster::class, fn (SyncCluster $job) => $job->cluster->is($cluster));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api2/json/version'));
    }

    public function test_cluster_changes_are_audited_without_the_secret(): void
    {
        Queue::fake();
        $this->fakeProxmox();
        $location = Location::factory()->create();

        $this->post(route('admin.clusters.store'), $this->payload($location));
        $cluster = Cluster::query()->sole();
        $this->put(route('admin.clusters.update', $cluster), $this->payload($location, ['name' => 'fra2-cluster', 'token_secret' => 'another-secret']))->assertSessionHasNoErrors();
        $this->delete(route('admin.clusters.destroy', $cluster));

        $this->assertSoftDeleted($cluster);
        $entries = AuditLog::query()->orderBy('id')->get();
        $this->assertSame(['cluster.created', 'cluster.updated', 'cluster.deleted'], $entries->pluck('action')->all());
        $this->assertSame([$this->admin->id], $entries->pluck('user_id')->unique()->all());
        $this->assertEqualsCanonicalizing(['name', 'token_secret'], $entries[1]->properties['changed'] ?? null);
        $this->assertStringNotContainsString('-secret', $entries->toJson());
    }

    public function test_a_cluster_is_not_saved_when_proxmox_rejects_the_token()
    {
        Queue::fake();
        Http::preventStrayRequests()->fake(['*' => Http::response(['data' => null], 401)]);
        $location = Location::factory()->create();

        $this->post(route('admin.clusters.store'), $this->payload($location))
            ->assertSessionHasErrors('hosts');

        $this->assertDatabaseCount('clusters', 0);
        Queue::assertNothingPushed();
    }

    public function test_a_token_without_read_permissions_is_rejected()
    {
        Queue::fake();
        // /version works for any valid token; /cluster/status needs Sys.Audit.
        $this->fakeProxmox([
            '*/api2/json/cluster/status' => Http::response(['data' => null], 403, []),
        ]);
        $location = Location::factory()->create();

        $this->post(route('admin.clusters.store'), $this->payload($location))
            ->assertSessionHasErrors('token_id');

        $this->assertDatabaseCount('clusters', 0);
    }

    public function test_self_signed_certificates_get_a_clear_error()
    {
        Http::preventStrayRequests()->fake([
            '*' => fn () => throw new ConnectionException('cURL error 60: SSL certificate problem: self-signed certificate'),
        ]);
        $location = Location::factory()->create();

        $this->post(route('admin.clusters.store'), $this->payload($location))
            ->assertSessionHasErrors(['hosts' => __('The TLS certificate of the Proxmox server could not be verified. Install a valid certificate (e.g. Let\'s Encrypt) or turn off "Verify TLS certificate" on a trusted network.')]);
    }

    public function test_input_is_validated()
    {
        $location = Location::factory()->create();

        $this->post(route('admin.clusters.store'), $this->payload($location, [
            'hosts' => ['https://pve1.example.com:8006'],
            'token_id' => 'root',
            'token_secret' => '',
        ]))->assertSessionHasErrors(['hosts.0', 'token_id', 'token_secret']);
    }

    public function test_updating_without_a_secret_keeps_the_stored_one()
    {
        Queue::fake();
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create(['token_secret' => 'stored-secret']);

        $this->put(route('admin.clusters.update', $cluster), $this->payload($cluster->location, [
            'name' => 'renamed',
            'token_secret' => '',
        ]))->assertSessionHasNoErrors();

        $cluster->refresh();
        $this->assertSame('renamed', $cluster->name);
        $this->assertSame('stored-secret', $cluster->token_secret);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'PVEAPIToken=proxmotion@pve!panel=stored-secret'));
    }

    public function test_the_location_of_a_cluster_with_servers_cannot_change(): void
    {
        Queue::fake();
        $this->fakeProxmox();
        $server = Server::factory()->create();
        $cluster = $server->cluster;
        $original = $cluster->location;
        $other = Location::factory()->create();

        $this->put(route('admin.clusters.update', $cluster), $this->payload($other, ['token_secret' => '']))
            ->assertSessionHasErrors(['location' => '1 servers of this cluster are in its location. Move them before you change it.']);
        $this->assertTrue($cluster->refresh()->location->is($original));

        // Other fields still change with the same location.
        $this->put(route('admin.clusters.update', $cluster), $this->payload($original, ['name' => 'renamed', 'token_secret' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame('renamed', $cluster->refresh()->name);

        // Terminated servers keep their own location and do not hold the cluster's.
        $server->forceFill(['status' => ServerStatus::Terminated])->save();
        $this->put(route('admin.clusters.update', $cluster), $this->payload($other, ['token_secret' => '']))
            ->assertSessionHasNoErrors();
        $this->assertTrue($cluster->refresh()->location->is($other));
    }

    public function test_the_location_of_a_cluster_an_unfinished_move_goes_to_cannot_change(): void
    {
        Queue::fake();
        $this->fakeProxmox();
        $target = Cluster::factory()->create();
        $move = $this->moveTo($target, ServerMoveStatus::Running);
        $move->server->forceFill(['status' => ServerStatus::Terminated])->save();
        $other = Location::factory()->create();

        $this->put(route('admin.clusters.update', $target), $this->payload($other, ['token_secret' => '']))
            ->assertSessionHasErrors('location');

        $move->forceFill(['status' => ServerMoveStatus::Failed, 'migrated_at' => now()])->save();
        $this->put(route('admin.clusters.update', $target), $this->payload($other, ['token_secret' => '']))
            ->assertSessionHasErrors('location');

        $move->forceFill(['status' => ServerMoveStatus::Succeeded, 'recorded_at' => now()])->save();
        $this->put(route('admin.clusters.update', $target), $this->payload($other, ['token_secret' => '']))
            ->assertSessionHasNoErrors();
    }

    public function test_cluster_location_change_preserves_placement_group_membership(): void
    {
        Queue::fake();
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        $node = Node::factory()->for($cluster)->create();
        $group = PlacementGroup::factory()->for($cluster->location)->create();
        $group->nodes()->attach($node);

        $this->put(route('admin.clusters.update', $cluster), $this->payload(Location::factory()->create(), ['token_secret' => '']))
            ->assertSessionHasErrors('location');

        $this->assertSame($group->location_id, $cluster->refresh()->location_id);
        $this->assertTrue($group->nodes()->whereKey($node->id)->exists());
    }

    public function test_the_secret_is_never_sent_to_the_browser()
    {
        $cluster = Cluster::factory()->create(['token_secret' => 'top-secret-value']);

        $this->get(route('admin.clusters.index'))->assertOk()->assertDontSee('top-secret-value');
        $this->get(route('admin.clusters.show', $cluster))->assertOk()->assertDontSee('top-secret-value');
    }

    public function test_the_unique_lock_of_a_sync_expires()
    {
        $job = new SyncCluster(Cluster::factory()->create());

        // A worker killed mid-sync must not block the cluster's syncs for good.
        $this->assertGreaterThanOrEqual($job->timeout, $job->uniqueFor);
        $this->assertLessThan(300, $job->uniqueFor, 'Expired before the next scheduled sync.');
    }

    public function test_the_cluster_page_shows_synced_infrastructure()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        (new SyncCluster($cluster))->handle(app(ClusterSynchronizer::class));

        $this->get(route('admin.clusters.show', $cluster))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clusters/Show')
                ->where('cluster.type', 'cluster')
                ->has('nodes', 2)
                ->has('nodes.0.storages', 3)
                ->has('templates', 1));
    }

    public function test_sync_can_be_triggered()
    {
        Queue::fake();
        $cluster = Cluster::factory()->create();

        $this->post(route('admin.clusters.sync', $cluster))->assertRedirect();

        Queue::assertPushed(SyncCluster::class);
    }

    public function test_node_placement_settings_can_be_changed()
    {
        $node = Node::factory()->create();

        $this->patch(route('admin.nodes.update', $node), [
            'is_maintenance' => true,
            'cpu_overcommit' => 2.5,
            'memory_overcommit' => 1,
            'disk_overcommit' => 1.2,
            'max_servers' => 50,
        ])->assertSessionHasNoErrors();

        $node->refresh();
        $this->assertTrue($node->is_maintenance);
        $this->assertSame('2.50', $node->cpu_overcommit);
        $this->assertSame(50, $node->max_servers);
    }

    public function test_over_commit_errors_speak_in_per_cent()
    {
        $node = Node::factory()->create();

        $this->patch(route('admin.nodes.update', $node), [
            'is_maintenance' => false,
            'cpu_overcommit' => 40,
            'memory_overcommit' => 1,
            'disk_overcommit' => 1,
        ])->assertSessionHasErrors(['cpu_overcommit' => 'Enter a CPU share between 10 % and 3200 %.']);
    }

    public function test_a_clusters_over_commit_is_set_on_its_nodes_and_new_nodes_start_with_it()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        $node = Node::factory()->for($cluster)->create(['cpu_overcommit' => 4]);
        $other = Node::factory()->create(['cpu_overcommit' => 4]);

        $this->put(route('admin.clusters.overcommit', $cluster), [
            'cpu_overcommit' => 2,
            'memory_overcommit' => 0.9,
            'disk_overcommit' => 1.5,
            'apply_to_nodes' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2.00', '0.90', '1.50'], [$cluster->refresh()->cpu_overcommit, $cluster->memory_overcommit, $cluster->disk_overcommit]);
        $this->assertSame('2.00', $node->refresh()->cpu_overcommit);
        $this->assertSame('4.00', $other->refresh()->cpu_overcommit, 'Other clusters keep theirs.');
        $this->assertTrue(AuditLog::query()->where('action', 'cluster.overcommit_changed')->sole()->properties['applied_to_nodes']);

        // Without apply_to_nodes only the cluster changes; the sync's new nodes start with it.
        $this->put(route('admin.clusters.overcommit', $cluster), [
            'cpu_overcommit' => 3,
            'memory_overcommit' => 1,
            'disk_overcommit' => 1,
            'apply_to_nodes' => false,
        ])->assertSessionHasNoErrors();
        $this->assertSame('2.00', $node->refresh()->cpu_overcommit);

        app(ClusterSynchronizer::class)->sync($cluster->refresh());

        $synced = $cluster->nodes()->whereKeyNot($node->id)->get();
        $this->assertNotEmpty($synced);
        $this->assertSame(['3.00'], $synced->pluck('cpu_overcommit')->unique()->values()->all());
        $this->assertSame('2.00', $node->refresh()->cpu_overcommit, 'A node the sync knows keeps its own.');
    }

    public function test_the_cluster_page_shows_what_is_booked_for_the_over_commit_preview()
    {
        $this->fakeProxmox();
        $cluster = Cluster::factory()->create();
        (new SyncCluster($cluster))->handle(app(ClusterSynchronizer::class));
        $node = $cluster->nodes()->firstOrFail();
        $node->forceFill(['cpu_cores' => 8, 'memory_bytes' => 16 * 1024 ** 3, 'cpu_overcommit' => 2])->save();
        Server::factory()->for($node)->create(['cpu_cores' => 3, 'memory_mib' => 2048]);

        $this->get(route('admin.clusters.show', $cluster))
            ->assertInertia(fn (Assert $page) => $page
                ->where('cluster.cpu_overcommit', 4)
                ->where('nodes.0.booked.cpu_cores', 3)
                ->where('nodes.0.booked.memory_mib', 2048)
                ->has('nodes.0.storages.0.booked_mib'));
    }

    public function test_only_storages_that_accept_vm_disks_can_be_used_for_servers()
    {
        $node = Node::factory()->create();
        $images = $node->storages()->forceCreate(['name' => 'local-lvm', 'type' => 'lvmthin', 'content' => ['images', 'rootdir']]);
        $isos = $node->storages()->forceCreate(['name' => 'local', 'type' => 'dir', 'content' => ['iso', 'backup']]);

        $this->patch(route('admin.storages.update', $images), ['use_for_servers' => true])->assertSessionHasNoErrors();
        $this->patch(route('admin.storages.update', $isos), ['use_for_servers' => true])->assertSessionHasErrors('use_for_servers');

        $this->assertTrue(Storage::query()->findOrFail($images->id)->use_for_servers);
        $this->assertFalse(Storage::query()->findOrFail($isos->id)->use_for_servers);
    }

    public function test_unticking_a_full_storage_ends_its_warning_at_once()
    {
        $node = Node::factory()->create();
        $storage = $node->storages()->forceCreate([
            'name' => 'nfs', 'type' => 'nfs', 'content' => ['images'], 'use_for_servers' => true,
            'used_bytes' => 96, 'total_bytes' => 100, 'health' => 'critical',
            'health_problems' => [['severity' => 'critical', 'message' => ':percent% of its space is used.', 'replace' => ['percent' => 96]]],
        ]);

        $this->patch(route('admin.storages.update', $storage), ['use_for_servers' => false])->assertSessionHasNoErrors();

        $storage->refresh();
        $this->assertSame(StorageHealth::Ok, $storage->health);
        $this->assertSame([], $storage->health_problems);

        // Ticked again, it is judged again.
        $this->patch(route('admin.storages.update', $storage), ['use_for_servers' => true])->assertSessionHasNoErrors();
        $this->assertSame(StorageHealth::Critical, $storage->refresh()->health);
    }

    public function test_an_unavailable_storage_cannot_be_ticked_but_can_be_unticked()
    {
        $node = Node::factory()->create();
        $storage = $node->storages()->forceCreate(['name' => 'pbs', 'type' => 'pbs', 'content' => ['backup'], 'is_available' => false, 'use_for_backups' => true]);
        $other = $node->storages()->forceCreate(['name' => 'nfs', 'type' => 'nfs', 'content' => ['images'], 'is_available' => false]);

        $this->patch(route('admin.storages.update', $other), ['use_for_servers' => true])->assertSessionHasErrors('use_for_servers');
        $this->assertFalse(Storage::query()->findOrFail($other->id)->use_for_servers);

        $this->patch(route('admin.storages.update', $storage), ['use_for_backups' => false])->assertSessionHasNoErrors();
        $this->assertFalse(Storage::query()->findOrFail($storage->id)->use_for_backups);
        $this->patch(route('admin.storages.update', $storage), ['use_for_backups' => true])->assertSessionHasErrors('use_for_backups');
    }

    public function test_a_storage_checkbox_returns_to_the_page_reached_through_an_inertia_link()
    {
        $node = Node::factory()->create();
        $storage = $node->storages()->forceCreate(['name' => 'local-lvm', 'type' => 'lvmthin', 'content' => ['images', 'rootdir']]);
        $inertia = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
        ];

        // The last page loaded in full, then the cluster page through a link:
        // pages send no Referer (Referrer-Policy: no-referrer).
        $this->get(route('admin.os-templates.index'))->assertOk();
        $this->get(route('admin.clusters.show', $node->cluster), $inertia)->assertOk();

        $this->patch(route('admin.storages.update', $storage), ['use_for_servers' => true], $inertia)
            ->assertRedirect(route('admin.clusters.show', $node->cluster))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        // Prefetches and failed visits do not move it.
        $this->get(route('admin.os-templates.index'), [...$inertia, 'Purpose' => 'prefetch'])->assertOk();
        $this->patch(route('admin.storages.update', $storage), ['use_for_servers' => false], $inertia)
            ->assertRedirect(route('admin.clusters.show', $node->cluster));
    }

    public function test_deleting_a_cluster_only_removes_it_from_the_panel()
    {
        Http::preventStrayRequests()->fake();
        $cluster = Cluster::factory()->create();

        $this->delete(route('admin.clusters.destroy', $cluster))->assertRedirect(route('admin.clusters.index'));

        $this->assertSoftDeleted($cluster);
        $removed = Cluster::withTrashed()->findOrFail($cluster->id);
        $this->assertSame('', $removed->token_secret);
        $this->assertFalse($removed->is_active);
        Http::assertNothingSent();
        $this->get(route('admin.clusters.show', $cluster))->assertNotFound();

        // Its location goes too, as nothing points at the removed cluster.
        $this->delete(route('admin.locations.destroy', $cluster->location))->assertRedirect(route('admin.locations.index'));
        $this->assertModelMissing($cluster);
    }

    public function test_an_unreachable_cluster_with_deleted_servers_is_removed_and_kept_as_their_history()
    {
        Http::preventStrayRequests()->fake();
        $cluster = Cluster::factory()->create(['name' => 'gone']);
        $cluster->forceFill(['last_sync_error' => 'Could not reach Proxmox'])->save();
        $node = Node::factory()->for($cluster)->create(['name' => 'pve9']);
        $server = Server::factory()->for($node)->create(['cluster_id' => $cluster->id, 'location_id' => $cluster->location_id, 'status' => ServerStatus::Active]);

        $this->delete(route('admin.clusters.destroy', $cluster))->assertRedirect();
        $this->assertNotSoftDeleted($cluster);

        $server->forceFill(['status' => ServerStatus::Terminated])->save();
        $this->delete(route('admin.clusters.destroy', $cluster))->assertRedirect(route('admin.clusters.index'));

        $this->assertSoftDeleted($cluster);
        $this->assertSoftDeleted($node);
        $this->assertTrue($server->refresh()->cluster->is($cluster));
        $this->get(route('admin.servers.show', $server))->assertOk();
        $this->get(route('admin.tasks.index'))->assertOk();
        $this->get(route('admin.servers.create'))->assertOk();
        $this->get(route('admin.clusters.index'))->assertInertia(fn ($page) => $page
            ->has('clusters', 0)
            ->has('removedNodes', 1)
            ->where('removedNodes.0.name', 'pve9')
            ->where('removedNodes.0.cluster', 'gone')
            ->where('removedNodes.0.cluster_removed', true)
            ->where('removedNodes.0.servers', 1));

        // The location holds that history, so it stays.
        $this->delete(route('admin.locations.destroy', $cluster->location))->assertRedirect();
        $this->assertModelExists($cluster->location);
        // A sync queued before does not bring its nodes back.
        $this->assertFalse(app(ClusterSynchronizer::class)->sync($cluster));
        $this->assertSoftDeleted($node);
    }

    private function moveTo(Cluster $target, ServerMoveStatus $status): ServerMove
    {
        $server = Server::factory()->create();
        $node = Node::factory()->create(['cluster_id' => $target->id]);
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $server->id,
            'kind' => ServerMoveKind::Location,
            'status' => $status,
            'source_location_id' => $server->location_id,
            'source_cluster_id' => $server->cluster_id,
            'source_node_id' => $server->node_id,
            'source_vmid' => $server->vmid,
            'target_location_id' => $target->location_id,
            'target_cluster_id' => $target->id,
            'target_node_id' => $node->id,
            'target_vmid' => 500,
        ])->save();

        return $move;
    }

    public function test_a_cluster_a_running_move_goes_to_cannot_be_deleted()
    {
        Http::preventStrayRequests()->fake();
        $target = Cluster::factory()->create();
        $move = $this->moveTo($target, ServerMoveStatus::Running);
        $pool = IpPool::factory()->create(['network' => '203.0.113.0/24', 'location_id' => $target->location_id]);
        $address = $pool->addresses()->create(['address' => '203.0.113.5']);
        $address->forceFill(['server_move_id' => $move->id])->save();

        $this->delete(route('admin.clusters.destroy', $target))->assertRedirect();

        $this->assertModelExists($target);
        $this->assertModelExists($move);
        $this->assertSame($move->id, IpAddress::query()->findOrFail($address->id)->server_move_id, 'The addresses held for the move stay held.');
    }

    public function test_a_cluster_with_finished_moves_keeps_them_as_history()
    {
        Http::preventStrayRequests()->fake();
        $move = $this->moveTo(Cluster::factory()->create(), ServerMoveStatus::Succeeded);
        $source = Cluster::query()->findOrFail($move->source_cluster_id);
        $move->server->forceFill(['cluster_id' => $move->target_cluster_id, 'node_id' => $move->target_node_id])->save();

        $this->delete(route('admin.clusters.destroy', $source))->assertRedirect();

        $this->assertSoftDeleted($source);
        $this->assertModelExists($move);
        $this->assertTrue($move->refresh()->sourceCluster->is($source));
    }

    public function test_the_database_refuses_to_delete_the_places_of_a_move()
    {
        $move = $this->moveTo(Cluster::factory()->create(), ServerMoveStatus::Running);

        try {
            DB::table('clusters')->where('id', $move->target_cluster_id)->delete();
            $this->fail('The cluster of a move was deleted.');
        } catch (QueryException) {
        }

        $this->assertModelExists($move);
    }

    public function test_webhook_deliveries_are_indexed_for_retries()
    {
        $this->assertContains(['status', 'next_attempt_at'], array_column(Schema::getIndexes('webhook_deliveries'), 'columns'));
    }
}
