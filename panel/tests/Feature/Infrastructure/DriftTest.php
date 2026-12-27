<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Dashboard\LiveMetrics;
use App\Domain\Infrastructure\DriftDetector;
use App\Enums\DriftType;
use App\Enums\GuestType;
use App\Enums\NotificationEvent;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Notice;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\ServerCreator;
use App\Proxmox\Data\VmResource;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

class DriftTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order());
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function detect(): void
    {
        $guests = app(ProxmoxClientFactory::class)->forCluster($this->cluster)->cluster()->guests();

        app(DriftDetector::class)->detect($this->cluster, $guests);
    }

    private function vm(): array
    {
        return $this->proxmox->vms[$this->server->vmid];
    }

    private function drift(DriftType $type): ServerDrift
    {
        return ServerDrift::query()->where('type', $type)->sole();
    }

    public function test_a_freshly_provisioned_server_has_no_drift()
    {
        $this->detect();

        $this->assertSame(0, ServerDrift::query()->count());
    }

    public function test_an_unknown_disk_size_is_not_reported_as_a_resource_change()
    {
        // Proxmox can list a VM with maxdisk 0 (seen on PVE 9.2.2).
        $this->proxmox->unknownDiskSize[$this->server->vmid] = true;

        $this->detect();

        $this->assertSame(0, ServerDrift::query()->count());
    }

    private function detectWithDisk(string $type, int $diskMib): void
    {
        app(DriftDetector::class)->detect($this->cluster, [new VmResource(
            vmid: $this->server->vmid,
            node: 'pve1',
            type: $type,
            name: $this->server->hostname,
            template: false,
            status: 'running',
            pool: $this->cluster->resource_pool,
            cpus: $this->server->cpu_cores,
            memoryBytes: $this->server->memory_mib * 1024 ** 2,
            diskBytes: $diskMib * 1024 ** 2,
        )]);
    }

    public function test_the_file_system_overhead_of_a_running_container_is_no_drift()
    {
        // Proxmox lists the file system of a running container: 3951 MiB of a 4 GiB volume on PVE 9.3.1.
        $this->server->forceFill(['guest_type' => GuestType::Lxc, 'disk_mib' => 4096])->save();

        $this->detectWithDisk('lxc', 3951);

        $this->assertSame(0, ServerDrift::query()->count());
    }

    public function test_another_disk_size_of_a_container_is_reported()
    {
        $this->server->forceFill(['guest_type' => GuestType::Lxc, 'disk_mib' => 4096])->save();

        $this->detectWithDisk('lxc', 7900);
        $this->assertSame(7900, $this->drift(DriftType::ResourceMismatch)->actual['disk_mib'] ?? null);

        $this->detectWithDisk('lxc', 2000);
        $this->assertSame(2000, $this->drift(DriftType::ResourceMismatch)->actual['disk_mib'] ?? null);
    }

    public function test_a_slightly_smaller_disk_of_a_vm_is_reported()
    {
        $this->detectWithDisk('qemu', $this->server->disk_mib - 100);

        $this->assertSame($this->server->disk_mib - 100, $this->drift(DriftType::ResourceMismatch)->actual['disk_mib'] ?? null);
    }

    public function test_a_deleted_vm_is_reported_and_the_server_can_be_marked_as_failed()
    {
        unset($this->proxmox->vms[$this->server->vmid]);

        $this->detect();
        $drift = $this->drift(DriftType::MissingVm);
        $this->assertSame($this->server->id, $drift->server_id);

        $this->actingAs($this->admin)->post(route('admin.drifts.mark-error', $drift));

        $this->assertSame(ServerStatus::Error, $this->server->refresh()->status);
        $this->assertSame('marked_error', $drift->refresh()->resolution);
        $this->assertSame('drift.marked_error', AuditLog::query()->latest('id')->firstOrFail()->action);
    }

    /** A move of the server that Proxmox made but the panel has not recorded yet. */
    private function unrecordedMove(Node $target, array $state = ['status' => ServerMoveStatus::Failed, 'migrated_at' => '2026-12-18 10:00:00']): ServerMove
    {
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $this->server->id,
            'kind' => ServerMoveKind::Node,
            'source_location_id' => $this->server->location_id,
            'source_cluster_id' => $this->server->cluster_id,
            'source_node_id' => $this->server->node_id,
            'source_vmid' => $this->server->vmid,
            'target_location_id' => $this->server->location_id,
            'target_cluster_id' => $this->server->cluster_id,
            'target_node_id' => $target->id,
            'target_vmid' => $this->server->vmid,
            ...$state,
        ])->save();

        return $move;
    }

    public function test_servers_whose_move_is_unfinished_or_settling_are_left_alone()
    {
        $pve2 = $this->addNode('pve2');
        $move = $this->unrecordedMove($pve2);
        unset($this->proxmox->vms[$this->server->vmid]);

        $this->detect();
        $this->assertSame(0, ServerDrift::query()->count());

        $move->forceFill(['migrated_at' => null, 'settling_at' => now()])->save();
        $this->detect();
        $this->assertSame(0, ServerDrift::query()->count());
    }

    public function test_drifts_are_not_applied_while_a_move_is_unfinished()
    {
        $pve2 = $this->addNode('pve2');
        $this->proxmox->vms[$this->server->vmid]['node'] = 'pve2';
        $this->detect();
        $mismatch = $this->drift(DriftType::NodeMismatch);
        $missing = new ServerDrift;
        $missing->forceFill([
            'cluster_id' => $this->cluster->id,
            'server_id' => $this->server->id,
            'vmid' => $this->server->vmid,
            'type' => DriftType::MissingVm,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        // A move Proxmox made after the drifts were reported, not recorded yet.
        $this->unrecordedMove($pve2);
        $nodeId = $this->server->node_id;

        $this->actingAs($this->admin)->post(route('admin.drifts.mark-error', $missing));
        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $mismatch));

        $this->server->refresh();
        $this->assertSame(ServerStatus::Active, $this->server->status);
        $this->assertSame($nodeId, $this->server->node_id);
        $this->assertNull($missing->refresh()->resolved_at);
        $this->assertNull($mismatch->refresh()->resolved_at);
    }

    public function test_a_vm_moved_to_another_node_can_be_accepted()
    {
        $pve2 = $this->addNode('pve2');
        $this->proxmox->vms[$this->server->vmid]['node'] = 'pve2';

        $this->detect();
        $drift = $this->drift(DriftType::NodeMismatch);
        $this->assertSame(['node' => 'pve2'], $drift->actual);

        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $drift));

        $this->assertSame($pve2->id, $this->server->refresh()->node_id);
        $this->assertNotNull($drift->refresh()->resolved_at);
    }

    public function test_accepting_a_node_change_moves_the_storage_to_the_new_node()
    {
        $pve2 = $this->addNode('pve2');
        $this->proxmox->vms[$this->server->vmid]['node'] = 'pve2';
        $this->assertNotSame($pve2->id, $this->server->storage->node_id);

        $this->detect();
        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $this->drift(DriftType::NodeMismatch)));

        $storage = $this->server->refresh()->storage;
        $this->assertNotNull($storage);
        $this->assertSame($pve2->id, $storage->node_id);
        $this->assertSame('local-lvm', $storage->name);
    }

    public function test_accepting_a_node_change_clears_a_storage_the_new_node_lacks()
    {
        $pve2 = $this->addNode('pve2');
        $pve2->storages()->update(['name' => 'zfs-pool']);
        $this->proxmox->vms[$this->server->vmid]['node'] = 'pve2';

        $this->detect();
        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $this->drift(DriftType::NodeMismatch)));

        $this->server->refresh();
        $this->assertSame($pve2->id, $this->server->node_id);
        $this->assertNull($this->server->storage_id);
    }

    public function test_a_guest_of_a_node_that_does_not_report_is_no_resource_or_power_drift()
    {
        // As Proxmox lists the guests of an offline node: unknown, with zeros.
        $this->proxmox->offlineNodes = ['pve1'];
        $this->proxmox->stats[$this->server->vmid] = ['maxcpu' => 0, 'maxmem' => 0, 'maxdisk' => 0, 'uptime' => 0];

        $this->detect();

        $this->assertSame(0, ServerDrift::query()->count());
    }

    public function test_accepting_never_takes_a_value_proxmox_did_not_know()
    {
        $drift = new ServerDrift;
        $drift->forceFill([
            'cluster_id' => $this->cluster->id,
            'server_id' => $this->server->id,
            'vmid' => $this->server->vmid,
            'type' => DriftType::ResourceMismatch,
            'expected' => ['cpu_cores' => $this->server->cpu_cores, 'memory_mib' => $this->server->memory_mib, 'disk_mib' => $this->server->disk_mib],
            'actual' => ['cpu_cores' => 0, 'memory_mib' => 8192, 'disk_mib' => 0],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ])->save();
        $cores = $this->server->cpu_cores;
        $disk = $this->server->disk_mib;

        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $drift));

        $this->server->refresh();
        $this->assertSame($cores, $this->server->cpu_cores);
        $this->assertSame(8192, $this->server->memory_mib);
        $this->assertSame($disk, $this->server->disk_mib);
    }

    public function test_resources_changed_in_proxmox_can_be_accepted()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['cores'] = 4;
        $this->proxmox->vms[$this->server->vmid]['config']['memory'] = 8192;

        $this->detect();
        $drift = $this->drift(DriftType::ResourceMismatch);
        $this->assertSame(['cpu_cores' => 4, 'memory_mib' => 8192, 'disk_mib' => 40960], $drift->actual);

        $this->actingAs($this->admin)->post(route('admin.drifts.accept', $drift));

        $server = $this->server->refresh();
        $this->assertSame(4, $server->cpu_cores);
        $this->assertSame(8192, $server->memory_mib);
    }

    public function test_the_running_vm_of_a_server_suspended_paused_is_no_drift()
    {
        $this->server->forceFill(['status' => ServerStatus::Suspended, 'suspend_mode' => SuspendMode::Pause])->save();

        $this->detect();

        $this->assertSame(0, ServerDrift::query()->visible()->count());
    }

    public function test_a_running_vm_of_a_suspended_server_is_reported_and_stopped_again()
    {
        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();

        $this->detect();
        $drift = ServerDrift::query()->visible()->sole();
        $this->assertSame(DriftType::PowerMismatch, $drift->type);

        $this->actingAs($this->admin)->post(route('admin.drifts.apply-power', $drift));
        $this->assertSame('stopped', $this->vm()['status']);

        $this->detect();
        $this->assertSame('gone', $drift->refresh()->resolution, 'The next sync closes it.');
    }

    public function test_administrators_are_told_about_a_stopped_server_once_after_the_grace_period()
    {
        $notices = fn (): int => Notice::query()->where('event', NotificationEvent::DriftDetected)->count();
        $this->proxmox->vms[$this->server->vmid]['status'] = 'stopped';

        $this->detect();
        $this->travel(30)->minutes();
        $this->detect();
        $this->assertSame(0, $notices());

        $this->travel(31)->minutes();
        $this->detect();
        $this->assertSame(1, $notices());

        $this->travel(5)->minutes();
        $this->detect();
        $this->assertSame(1, (int) Notice::query()->where('event', NotificationEvent::DriftDetected)->sole()->occurrences);
    }

    public function test_a_stopped_vm_of_an_active_server_is_only_shown_after_the_grace_period()
    {
        $this->proxmox->vms[$this->server->vmid]['status'] = 'stopped';

        $this->detect();
        $this->assertSame(1, ServerDrift::query()->count());
        $this->assertSame(0, ServerDrift::query()->visible()->count());

        $this->travel(61)->minutes();
        $this->detect();

        $this->assertSame(1, ServerDrift::query()->visible()->count());
        $this->assertSame(1, ServerDrift::query()->count(), 'The same drift is updated, not recorded again.');
    }

    public function test_vms_in_the_pool_that_the_panel_does_not_know_are_reported()
    {
        $this->proxmox->addVm(500, 'stray.example.com');
        $this->proxmox->addVm(501, 'outside.example.com', pool: null);

        $this->detect();

        $drift = $this->drift(DriftType::UnmanagedVm);
        $this->assertSame(500, $drift->vmid);
        $this->assertNull($drift->server_id);
        $this->assertSame('stray.example.com', $drift->actual['name'] ?? null);
    }

    public function test_drifts_close_by_themselves_once_proxmox_matches_again()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['cores'] = 4;
        $this->detect();
        $drift = $this->drift(DriftType::ResourceMismatch);

        $this->proxmox->vms[$this->server->vmid]['config']['cores'] = 2;
        $this->detect();

        $this->assertSame('gone', $drift->refresh()->resolution);
    }

    public function test_servers_with_a_running_task_are_left_alone()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['cores'] = 4;
        $this->detect();
        $drift = $this->drift(DriftType::ResourceMismatch);

        $task = new Task;
        $task->forceFill(['server_id' => $this->server->id, 'type' => TaskType::Reboot, 'status' => TaskStatus::Running, 'steps' => []])->save();
        unset($this->proxmox->vms[$this->server->vmid]);
        $this->detect();

        $this->assertNull($drift->refresh()->resolved_at, 'Not closed while the server was skipped.');
        $this->assertFalse(ServerDrift::query()->where('type', DriftType::MissingVm)->exists());
    }

    public function test_dismissed_drifts_stay_hidden_while_they_last()
    {
        $this->proxmox->vms[$this->server->vmid]['config']['cores'] = 4;
        $this->detect();
        $drift = $this->drift(DriftType::ResourceMismatch);

        $this->actingAs($this->admin)->post(route('admin.drifts.dismiss', $drift));
        $this->detect();

        $this->assertSame(1, ServerDrift::query()->count());
        $this->assertSame(0, ServerDrift::query()->visible()->count());
    }

    public function test_ignored_drifts_are_listed_and_can_be_shown_again()
    {
        $this->proxmox->addVm(500, 'stray.example.com');
        $this->detect();
        $drift = $this->drift(DriftType::UnmanagedVm);
        $this->actingAs($this->admin)->post(route('admin.drifts.dismiss', $drift));

        $this->get(route('admin.drifts.index'))->assertInertia(fn (Assert $page) => $page
            ->has('drifts.data', 0)
            ->has('ignored', 1)
            ->where('ignored.0.vmid', 500)
            ->whereType('ignored.0.dismissed_at', 'string'));

        $this->from(route('admin.drifts.index'))
            ->post(route('admin.drifts.restore', $drift))
            ->assertRedirect(route('admin.drifts.index'));

        $this->assertNull($drift->refresh()->dismissed_at);
        $this->assertSame(1, ServerDrift::query()->visible()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'drift.restored')->exists());
        // Only an ignored drift can be shown again.
        $this->post(route('admin.drifts.restore', $drift))->assertNotFound();
    }

    public function test_the_vm_counts_leave_out_vms_outside_the_pool_and_ignored_ones()
    {
        $this->proxmox->addVm(500, 'stray.example.com');
        $this->proxmox->addVm(501, 'outside.example.com', pool: null);
        $this->detect();
        $count = function (): int {
            app(LiveMetrics::class)->collect($this->cluster->refresh());
            $nodes = LiveMetrics::cluster($this->cluster->id)['nodes'];

            return array_sum(array_column($nodes, 'vms_running')) + array_sum(array_column($nodes, 'vms_stopped'));
        };

        // The server's VM and the stray one in the pool, not the VM outside it.
        $this->assertSame(2, $count());

        $this->actingAs($this->admin)->post(route('admin.drifts.dismiss', $this->drift(DriftType::UnmanagedVm)));

        $this->assertSame(1, $count());
    }

    public function test_admins_see_the_report_on_the_dashboard_the_list_and_the_server_page()
    {
        unset($this->proxmox->vms[$this->server->vmid]);
        $this->detect();
        $this->actingAs($this->admin);

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page->where('alerts', fn ($alerts) => collect($alerts)->firstWhere('key', 'drift')['count'] === 1));
        $this->get(route('admin.drifts.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/drifts/Index')
            ->where('drifts.data.0.type', 'missing_vm')
            ->where('drifts.data.0.server.uuid', $this->server->uuid));
        $this->get(route('admin.servers.show', $this->server))->assertInertia(fn (Assert $page) => $page
            ->where('drifts.0.type', 'missing_vm'));
    }

    public function test_drifts_from_another_cluster_cannot_be_accepted_or_mark_a_moved_server_error()
    {
        $oldCluster = Cluster::factory()->create();
        $oldNode = Node::factory()->for($oldCluster)->create(['name' => 'old1']);

        $nodeDrift = ServerDrift::query()->forceCreate([
            'cluster_id' => $oldCluster->id,
            'server_id' => $this->server->id,
            'vmid' => $this->server->vmid,
            'type' => DriftType::NodeMismatch,
            'expected' => ['node' => 'pve1'],
            'actual' => ['node' => $oldNode->name],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $missingDrift = ServerDrift::query()->forceCreate([
            'cluster_id' => $oldCluster->id,
            'server_id' => $this->server->id,
            'vmid' => $this->server->vmid,
            'type' => DriftType::MissingVm,
            'expected' => ['node' => 'old1'],
            'actual' => [],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $originalNodeId = $this->server->refresh()->node_id;
        $originalStatus = $this->server->status;

        $this->actingAs($this->admin)
            ->post(route('admin.drifts.accept', $nodeDrift))
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame($originalNodeId, $this->server->refresh()->node_id);
        $this->assertNull($nodeDrift->refresh()->resolved_at);

        $this->actingAs($this->admin)
            ->post(route('admin.drifts.mark-error', $missingDrift))
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');
        $this->assertSame($originalStatus, $this->server->refresh()->status);
        $this->assertNull($missingDrift->refresh()->resolved_at);
    }
}
