<?php

declare(strict_types=1);

namespace Tests\Feature\Servers;

use App\Domain\Servers\ServerPower;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\PowerAction;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\StorageHealth;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Jobs\StopProxmoxTask;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Snapshot;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Moves\DiskMover;
use App\Provisioning\Pipelines\MoveDiskPipeline;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\ServerCreator;
use App\Provisioning\StaleVolumes;
use App\Provisioning\TaskRunner;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Moving a server's disk to another storage of its node (DiskMover,
 * MoveDiskPipeline).
 */
class DiskMoveTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    private Storage $ssd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->ssd = $this->node->storages()->forceCreate([
            'name' => 'fast-ssd',
            'type' => 'dir',
            'content' => ['images'],
            'is_shared' => false,
            'is_available' => true,
            'use_for_servers' => false,
            'total_bytes' => 400 * 1024 ** 3,
            'used_bytes' => 0,
        ]);
    }

    public function test_the_disk_moves_to_another_storage_of_the_node()
    {
        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('diskMove.storage', 'local-lvm')
                ->where('diskMove.unavailable', null)
                ->has('diskMove.targets', 1)
                ->where('diskMove.targets.0.name', 'fast-ssd')
                ->where('diskMove.targets.0.fits', true));

        $this->actingAs($this->admin)
            ->post(route('admin.servers.disk-move', $this->server), ['storage' => $this->ssd->id])
            ->assertSessionHasNoErrors();

        $task = $this->server->tasks()->where('type', TaskType::MoveDisk)->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        // Every disk moves, the boot disk first and the cloud-init drive last, which keeps its format.
        $vmid = $this->server->vmid;
        $this->assertSame([
            ['vmid' => $vmid, 'disk' => 'scsi0', 'storage' => 'fast-ssd', 'format' => 'qcow2', 'delete' => '1'],
            ['vmid' => $vmid, 'disk' => 'ide2', 'storage' => 'fast-ssd', 'delete' => '1'],
        ], $this->proxmox->diskMoves);
        $this->assertStringStartsWith('fast-ssd:', (string) $this->proxmox->vms[$vmid]['config']['scsi0']);
        $this->assertMatchesRegularExpression('/^fast-ssd:vm-\d+-cloudinit,/', (string) $this->proxmox->vms[$vmid]['config']['ide2']);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        $this->assertTrue(AuditLog::query()->where('action', 'server.disk_move_requested')->exists());
    }

    public function test_a_legacy_partial_success_can_be_completed_on_the_current_storage(): void
    {
        $mover = app(DiskMover::class);
        $task = $mover->move($this->server, $this->ssd, $this->admin)->refresh();
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['tpmstate0'] = "local-lvm:vm-{$vmid}-disk-2,size=4M,version=v2.0";
        $task->completeStep('move_disk', 'Some small disks (EFI disk, TPM state or cloud-init drive) stayed where they were because Proxmox refused to move them now; the server works as before.');

        $this->assertTrue(DiskMover::targets($this->server->refresh())->contains($this->ssd));
        $this->proxmox->vms[$vmid]['status'] = 'stopped';
        $this->proxmox->diskMoves = [];
        $retry = $mover->move($this->server, $this->ssd, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $retry->status, (string) $retry->error);
        $this->assertSame(['tpmstate0'], array_column($this->proxmox->diskMoves, 'disk'));
        $this->assertFalse(DiskMover::targets($this->server->refresh())->contains($this->ssd));
    }

    public function test_the_server_page_names_the_physical_disks_its_storage_lives_on()
    {
        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page->where('server.storage_disks', null));

        $this->storage->forceFill(['disk_backing' => 'lvm:pve', 'disk_devpaths' => ['/dev/nvme0n1', '/dev/sdb'], 'disk_guessed' => false])->save();
        (new NodeDisk)->forceFill(['node_id' => $this->node->id, 'devpath' => '/dev/sdb', 'model' => 'Disk B', 'type' => 'hdd', 'size_bytes' => 4 * 1024 ** 4, 'health' => StorageHealth::Warning])->save();
        (new NodeDisk)->forceFill(['node_id' => $this->node->id, 'devpath' => '/dev/nvme0n1', 'model' => 'Disk A', 'type' => 'nvme', 'size_bytes' => 1024 ** 4, 'health' => StorageHealth::Ok])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('server.storage_disks.backing', 'lvm:pve')
                ->where('server.storage_disks.guessed', false)
                ->where('server.storage_disks.disks.0.devpath', '/dev/nvme0n1')
                ->where('server.storage_disks.disks.0.model', 'Disk A')
                ->where('server.storage_disks.disks.1.devpath', '/dev/sdb')
                ->where('server.storage_disks.disks.1.health', 'warning'));
    }

    public function test_old_copies_are_deleted_through_the_vm_when_the_token_may_not_delete_from_the_storage(): void
    {
        $this->proxmox->storageDeletesNeedAllocate = true;
        $vmid = $this->server->vmid;
        $old = (string) strstr((string) $this->proxmox->vms[$vmid]['config']['ide2'], ',', true);

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([$old], array_column(StaleVolumes::entries($this->server->refresh()), 'volume'));
        // Still open: no unused disk is attached to the running VM.
        $this->assertSame([], preg_grep('/^unused/', array_keys($this->proxmox->vms[$vmid]['config'])));

        app(ServerPower::class)->request($this->server, PowerAction::Reboot, $this->admin, null);

        $this->assertNull($this->server->refresh()->stale_volumes);
        $this->assertSame([], $this->proxmox->leftoverVolumes['local-lvm'], 'Freed through the VM once it restarted.');
        $this->assertSame([], preg_grep('/^unused/', array_keys($this->proxmox->vms[$vmid]['config'])));

        // The return move is no longer blocked by the old copy.
        $this->proxmox->diskMoves = [];
        $back = app(DiskMover::class)->move($this->server, $this->storage, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $back->status, (string) $back->error);
    }

    public function test_an_old_copy_of_another_vm_is_never_attached_to_the_server(): void
    {
        $this->proxmox->storageDeletesNeedAllocate = true;
        $vmid = $this->server->vmid;
        $config = $this->proxmox->vms[$vmid]['config'];
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => 'local-lvm:vm-4242-disk-0', 'vmid' => 4242, 'in_use' => false];

        $client = app(ProxmoxClientFactory::class)->forCluster($this->server->cluster);
        $this->assertFalse(StaleVolumes::remove($client, $this->node->name, 'local-lvm:vm-4242-disk-0', $config, $vmid));
        $this->assertContains('local-lvm:vm-4242-disk-0', array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
        $this->assertSame([], preg_grep('/^unused/', array_keys($this->proxmox->vms[$vmid]['config'])));
    }

    public function test_a_busy_cloud_init_drive_blocks_the_return_move_until_restart(): void
    {
        $vmid = $this->server->vmid;
        $old = (string) strstr((string) $this->proxmox->vms[$vmid]['config']['ide2'], ',', true);

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        // Still in use by the running VM: Proxmox could not delete it.
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([['cluster_id' => $this->server->cluster_id, 'node' => $this->node->name, 'vmid' => $vmid, 'volume' => $old]], StaleVolumes::entries($this->server->refresh()));
        $this->assertStringContainsString('next start or restart', (string) collect($task->steps)->firstWhere('key', 'move_disk')['message']);

        // Moving back meanwhile is refused before anything is copied: the drive's name is taken there.
        $this->proxmox->diskMoves = [];
        try {
            app(DiskMover::class)->move($this->server, $this->storage, $this->admin);
            $this->fail('The move back was not refused.');
        } catch (ProvisioningException $e) {
            $this->assertStringContainsString('restarts', $e->getMessage());
        }
        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame(1, $this->server->tasks()->where('type', TaskType::MoveDisk)->count());
        $this->assertStringStartsWith('fast-ssd:', (string) $this->proxmox->vms[$vmid]['config']['scsi0']);

        app(ServerPower::class)->request($this->server, PowerAction::Reboot, $this->admin, null);

        $this->assertNull($this->server->refresh()->stale_volumes);
        $this->assertSame([], $this->proxmox->leftoverVolumes['local-lvm']);

        $retry = app(DiskMover::class)->move($this->server, $this->storage, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $retry->status, (string) $retry->error);
        $this->assertSame(['scsi0', 'ide2'], array_column($this->proxmox->diskMoves, 'disk'));
        $this->assertSame($this->storage->id, $this->server->refresh()->storage_id);
    }

    public function test_an_old_copy_on_another_storage_does_not_refuse_the_move(): void
    {
        app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $this->assertNotSame([], StaleVolumes::entries($this->server->refresh()));

        $third = $this->node->storages()->forceCreate([
            'name' => 'third', 'type' => 'dir', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => false, 'total_bytes' => 400 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        $task = app(DiskMover::class)->move($this->server, $third, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function refusedDisks(): array
    {
        return [
            'EFI' => ['efidisk0', ['efidisk0', 'tpmstate0', 'ide2']],
            'TPM' => ['tpmstate0', ['tpmstate0', 'ide2']],
            'cloud-init' => ['ide2', ['ide2']],
        ];
    }

    /** @param list<string> $remaining */
    #[DataProvider('refusedDisks')]
    public function test_a_refused_disk_fails_the_move_and_only_remaining_disks_move_after_stopping(string $key, array $remaining): void
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['efidisk0'] = "local-lvm:vm-{$vmid}-disk-1,efitype=4m,size=4M";
        $this->proxmox->vms[$vmid]['config']['tpmstate0'] = "local-lvm:vm-{$vmid}-disk-2,size=4M,version=v2.0";
        $this->proxmox->vms[$vmid]['config']['ide0'] = 'local:iso/installer.iso,media=cdrom';
        $this->proxmox->refuseDiskMoves = [$key];
        // A TPM state moves only while the VM is off.
        $this->proxmox->vms[$vmid]['status'] = 'stopped';

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString($key, (string) $task->error);
        $this->assertStringContainsString('fast-ssd', (string) $task->error);
        $this->assertStringContainsString('retry', (string) $task->error);
        $this->assertStringStartsWith('local-lvm:', (string) $this->proxmox->vms[$vmid]['config'][$key]);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);

        app(ServerPower::class)->request($this->server, PowerAction::Stop, $this->admin, null);
        $this->assertTrue(DiskMover::targets($this->server->refresh())->contains($this->ssd));
        // Enough room for the remaining disks, but not a second boot disk.
        $this->ssd->forceFill(['used_bytes' => 399 * 1024 ** 3])->save();
        $this->actingAs($this->admin)->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('diskMove.targets.0.id', $this->ssd->id)
                ->where('diskMove.targets.0.fits', true));

        $this->proxmox->refuseDiskMoves = [];
        $this->proxmox->diskMoves = [];
        $this->post(route('admin.servers.disk-move', $this->server), ['storage' => $this->ssd->id])
            ->assertSessionHasNoErrors();

        $retry = $this->server->tasks()->where('type', TaskType::MoveDisk)->latest('id')->firstOrFail();
        $this->assertSame(TaskStatus::Succeeded, $retry->status, (string) $retry->error);
        $this->assertSame($remaining, array_column($this->proxmox->diskMoves, 'disk'));
        $this->assertSame('local:iso/installer.iso,media=cdrom', $this->proxmox->vms[$vmid]['config']['ide0']);
        $this->assertFalse(DiskMover::targets($this->server->refresh())->contains($this->ssd));
    }

    public function test_an_old_copy_whose_name_the_vm_uses_again_is_forgotten_not_deleted()
    {
        $vmid = $this->server->vmid;
        $live = (string) strstr((string) $this->proxmox->vms[$vmid]['config']['scsi0'], ',', true);
        // E.g. a reinstall or a move back created a live disk under the old copy's name,
        // on a storage that would delete it although the VM uses it.
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $live, 'vmid' => $vmid, 'in_use' => false];
        $this->server->forceFill(['stale_volumes' => [$live]])->save();

        app(ServerPower::class)->request($this->server, PowerAction::Reboot, $this->admin, null);

        $this->assertNull($this->server->refresh()->stale_volumes);
        $this->assertContains($live, array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
    }

    public function test_a_start_of_a_running_server_keeps_old_copies_its_qemu_process_may_hold()
    {
        $vmid = $this->server->vmid;
        // An old copy of a moved disk, no longer named by the configuration.
        $old = "local-lvm:vm-{$vmid}-disk-9";
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $old, 'vmid' => $vmid, 'in_use' => false];
        $this->server->forceFill(['stale_volumes' => [$old]])->save();
        $this->proxmox->vms[$vmid]['status'] = 'running';

        app(ServerPower::class)->request($this->server, PowerAction::Start, $this->admin, null);

        $this->assertSame([$old], $this->server->refresh()->stale_volumes);
        $this->assertContains($old, array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
    }

    public function test_a_start_of_a_stopped_server_deletes_old_copies()
    {
        $vmid = $this->server->vmid;
        // An old copy of a moved disk, no longer named by the configuration.
        $old = "local-lvm:vm-{$vmid}-disk-9";
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $old, 'vmid' => $vmid, 'in_use' => false];
        $this->server->forceFill(['stale_volumes' => [$old]])->save();
        $this->proxmox->vms[$vmid]['status'] = 'stopped';

        app(ServerPower::class)->request($this->server, PowerAction::Start, $this->admin, null);

        $this->assertNull($this->server->refresh()->stale_volumes);
        $this->assertNotContains($old, array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
    }

    public function test_old_copies_are_kept_while_the_vm_cannot_be_found_on_its_node()
    {
        $vmid = $this->server->vmid;
        $old = "local-lvm:vm-{$vmid}-cloudinit";
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $old, 'vmid' => $vmid, 'in_use' => false];
        $this->server->forceFill(['stale_volumes' => [$old]])->save();
        unset($this->proxmox->vms[$vmid]);

        app(StaleVolumes::class)->clean($this->server);

        $this->assertSame([$old], $this->server->refresh()->stale_volumes);
        $this->assertContains($old, array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
    }

    public function test_stale_volumes_keeps_volumes_while_snapshots_exist(): void
    {
        $vmid = $this->server->vmid;
        $old = "local-lvm:vm-{$vmid}-cloudinit";
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $old, 'vmid' => $vmid, 'in_use' => false];
        $this->proxmox->snapshots[$vmid]['snap1'] = ['description' => 'keep', 'snaptime' => 100];
        $this->server->forceFill(['stale_volumes' => [$old]])->save();

        app(StaleVolumes::class)->clean($this->server);

        $this->assertSame([$old], $this->server->refresh()->stale_volumes);
        $this->assertContains($old, array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid'));
    }

    public function test_stale_volumes_with_pending_keeps_both_active_and_pending_volumes(): void
    {
        $refs = StaleVolumes::referenced(StaleVolumes::withPending(
            ['ide2' => 'local-lvm:vm-5-cloudinit,media=cdrom'],
            ['ide2' => 'ssd:vm-5-cloudinit,media=cdrom', 'unused0' => 'nfs:5/vm-5-disk-0.qcow2'],
        ));

        $this->assertSame(['local-lvm:vm-5-cloudinit', 'ssd:vm-5-cloudinit', 'nfs:5/vm-5-disk-0.qcow2'], $refs);
    }

    public function test_stale_volumes_reads_the_volumes_a_configuration_names()
    {
        $this->assertSame(
            ['local-lvm:vm-5-disk-0', 'nfs:5/vm-5-disk-1.qcow2', 'local-lvm:vm-5-cloudinit', 'local-lvm:vm-5-disk-2'],
            StaleVolumes::referenced([
                'scsi0' => 'local-lvm:vm-5-disk-0,size=32G',
                'scsi1' => 'nfs:5/vm-5-disk-1.qcow2,size=8G',
                'ide2' => 'local-lvm:vm-5-cloudinit,media=cdrom',
                'unused0' => 'local-lvm:vm-5-disk-2',
                'ide0' => 'none,media=cdrom',
                'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0',
                'name' => 'web',
                'cores' => 2,
            ]),
        );
    }

    public function test_old_copies_of_another_cluster_node_or_vmid_are_dropped_not_deleted()
    {
        $vmid = $this->server->vmid;
        $foreign = 'local-lvm:vm-4242-cloudinit';
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => $foreign, 'vmid' => 4242, 'in_use' => false];
        $this->proxmox->leftoverVolumes['local-lvm'][] = ['volid' => "local-lvm:vm-{$vmid}-disk-9", 'vmid' => $vmid, 'in_use' => false];
        $this->server->forceFill(['stale_volumes' => [
            // Left before the server moved here from VMID 4242 of another cluster.
            ['cluster_id' => $this->server->cluster_id + 1, 'node' => $this->node->name, 'vmid' => 4242, 'volume' => $foreign],
            // Its own VMID, but another node.
            ['cluster_id' => $this->server->cluster_id, 'node' => 'elsewhere', 'vmid' => $vmid, 'volume' => "local-lvm:vm-{$vmid}-disk-9"],
            // A plain id naming another VM's volume.
            $foreign,
        ]])->save();

        app(StaleVolumes::class)->clean($this->server);

        $this->assertNull($this->server->refresh()->stale_volumes);
        $left = array_column($this->proxmox->leftoverVolumes['local-lvm'], 'volid');
        $this->assertContains($foreign, $left);
        $this->assertContains("local-lvm:vm-{$vmid}-disk-9", $left);
    }

    public function test_a_reinstall_drops_old_copies_whose_names_the_new_vm_reuses()
    {
        app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $this->assertNotNull($this->server->refresh()->stale_volumes);

        $task = app(ServerReinstaller::class)->request($this->server, $this->osTemplate, [], $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertNull($this->server->refresh()->stale_volumes);
    }

    public function test_the_boot_disk_is_recorded_on_its_new_storage_when_a_later_disk_fails()
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi1'] = "local-lvm:vm-{$vmid}-disk-5,size=50G";
        $this->proxmox->refuseDiskMoves = ['scsi1'];

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringStartsWith('fast-ssd:', (string) $this->proxmox->vms[$vmid]['config']['scsi0']);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        // A data disk is Proxmox's to delete (delete=1), never the panel's.
        $this->assertNull($this->server->stale_volumes);
    }

    public function test_a_retry_reserves_the_full_size_of_the_remaining_data_disk(): void
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi1'] = "local-lvm:vm-{$vmid}-disk-5,size=50G";
        $this->proxmox->refuseDiskMoves = ['scsi1'];
        $mover = app(DiskMover::class);
        $mover->move($this->server, $this->ssd, $this->admin);
        $this->server->refresh();

        Queue::fake([RunServerTask::class]);
        $placer = app(NodePlacer::class);
        $before = $placer->freeDiskMib($this->ssd, $this->node);
        $mover->move($this->server, $this->ssd, $this->admin);

        $queuedTo = new \ReflectionMethod(DiskMover::class, 'queuedTo');
        $this->assertSame(50 * 1024, $queuedTo->invoke(null, $this->ssd));
        $this->assertSame($before - 50 * 1024, $placer->freeDiskMib($this->ssd, $this->node));
    }

    public function test_a_lost_connection_while_a_disk_moves_does_not_fail_the_move()
    {
        Sleep::fake();
        $this->proxmox->runningPolls['qmmove'] = 2;
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 3;

        $this->actingAs($this->admin)
            ->post(route('admin.servers.disk-move', $this->server), ['storage' => $this->ssd->id])
            ->assertSessionHasNoErrors();

        $task = $this->server->tasks()->where('type', TaskType::MoveDisk)->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(0, $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#']);
        $this->assertCount(2, $this->proxmox->diskMoves, 'Each disk is moved once.');
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_snapshots_taken_outside_the_panel_refuse_the_move()
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['parent'] = 'by-hand';

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringContainsString('snapshots on Proxmox', (string) $task->error);
        $this->assertFalse(DiskMover::targets($this->server->refresh())->contains($this->storage));
        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame($this->storage->id, $this->server->refresh()->storage_id);
    }

    public function test_a_lost_move_response_waits_for_the_copy_without_replaying_it(): void
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $task->forceFill(['stage' => 'move'])->save();
        $vmid = $this->server->vmid;
        $this->proxmox->timeouts['POST #/move_disk$#'] = 1;
        $pipeline = app(MoveDiskPipeline::class);
        $this->assertSame(30, $pipeline->runStage($task, 'move'));
        $this->assertTrue($task->refresh()->stageValue('start_unknown'));
        $this->proxmox->activeTasks[$vmid] = ["UPID:{$this->node->name}:00001234:00ABCDEF:6512ABCD:qmmove:{$vmid}:proxmotion@pve!panel:"];
        $this->assertSame(15, $pipeline->runStage($task, 'move'));
        $this->assertSame($this->proxmox->activeTasks[$vmid][0], $task->refresh()->stageValue('upid'));
        $this->proxmox->activeTasks[$vmid] = [];
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "fast-ssd:vm-$vmid-disk-0,size=40G";
        $pipeline->runStage($task, 'move');
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        $this->assertNotContains('scsi0', array_column($this->proxmox->diskMoves, 'disk'));
    }

    public function test_a_lost_disk_reconciliation_job_can_be_abandoned_only_once_idle(): void
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $task->forceFill(['stage' => 'move', 'status' => TaskStatus::Running, 'heartbeat_at' => now()->subHours(2)])->save();
        $task->rememberForStage(['start_unknown' => true]);
        $vmid = $this->server->vmid;
        $this->proxmox->activeTasks[$vmid] = ["UPID:{$this->node->name}:00001234:00ABCDEF:6512ABCD:qmmove:{$vmid}:proxmotion@pve!panel:"];
        $this->actingAs($this->admin)->post(route('admin.tasks.fail', $task))->assertRedirect();
        $this->assertSame(TaskStatus::Running, $task->refresh()->status);
        $this->proxmox->activeTasks[$vmid] = [];
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "fast-ssd:vm-$vmid-disk-0,size=40G";
        $this->post(route('admin.tasks.fail', $task))->assertRedirect();
        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_a_copy_finished_before_reconciliation_is_recorded_without_a_second_request(): void
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $task->forceFill(['stage' => 'move'])->save();
        $vmid = $this->server->vmid;
        $this->proxmox->timeouts['POST #/move_disk$#'] = 1;
        $pipeline = app(MoveDiskPipeline::class);
        $this->assertSame(30, $pipeline->runStage($task, 'move'));
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "fast-ssd:vm-$vmid-disk-0,size=40G";
        $pipeline->runStage($task->refresh(), 'move');
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        $this->assertNotContains('scsi0', array_column($this->proxmox->diskMoves, 'disk'));
    }

    public function test_a_disk_move_past_its_deadline_records_where_the_boot_disk_is()
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $task->forceFill(['stage' => 'move'])->save();
        $this->proxmox->vms[$this->server->vmid]['config']['scsi0'] = (string) preg_replace('/^[^:]+:/', 'fast-ssd:', (string) $this->proxmox->vms[$this->server->vmid]['config']['scsi0']);

        app(MoveDiskPipeline::class)->deadlineExceeded($task->refresh(), 'move');

        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_a_running_disk_move_is_stopped_before_an_administrator_abandons_it()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $upid = "UPID:{$this->node->name}:00001234:00ABCDEF:6512ABCD:qmmove:{$this->server->vmid}:proxmotion@pve!panel:";
        $task->forceFill(['stage' => 'move', 'status' => TaskStatus::Running, 'heartbeat_at' => now()->subHours(2)])->save();
        $task->rememberForStage(['upid' => $upid]);
        $this->proxmox->runningPolls['qmmove'] = 5;

        $this->actingAs($this->admin)->post(route('admin.tasks.fail', $task))->assertRedirect();

        $this->assertNotSame(TaskStatus::Failed, $task->refresh()->status);
        Queue::assertPushed(StopProxmoxTask::class, fn (StopProxmoxTask $job) => $job->upid === $upid);
    }

    public function test_the_wait_for_a_disk_move_outlasts_the_tasks_deadline()
    {
        Queue::fake([RunServerTask::class]);
        $this->proxmox->runningPolls['qmmove'] = 100;
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);

        $job = new RunServerTask($task->refresh());
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $task->refresh();
        $this->assertSame('move', $task->stage);
        // deadlineExceeded() stops a move that runs too long; the wait itself never gives up first.
        $this->assertGreaterThanOrEqual(now()->getTimestamp() + MoveDiskPipeline::DEADLINE_MINUTES * 60 + 3000, $task->stageValue('upid_deadline'));
    }

    public function test_an_abandoned_disk_move_records_where_the_boot_disk_is()
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $task->forceFill(['stage' => 'move'])->save();
        $task->rememberForStage(['upid' => "UPID:{$this->node->name}:00001234:00ABCDEF:6512ABCD:qmmove:{$this->server->vmid}:proxmotion@pve!panel:"]);
        $this->proxmox->vms[$this->server->vmid]['config']['scsi0'] = (string) preg_replace('/^[^:]+:/', 'fast-ssd:', (string) $this->proxmox->vms[$this->server->vmid]['config']['scsi0']);

        $this->assertFalse(app(MoveDiskPipeline::class)->stillRunning($task->refresh()));

        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_moves_to_a_shared_storage_count_from_every_node_of_the_cluster()
    {
        Queue::fake([RunServerTask::class]);
        $shared = fn (Node $node) => $node->storages()->forceCreate([
            'name' => 'ceph', 'type' => 'rbd', 'content' => ['images'], 'is_shared' => true, 'is_available' => true,
            'use_for_servers' => true, 'total_bytes' => 400 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        $here = $shared($this->node);
        $there = $shared(Node::factory()->for($this->cluster)->create(['name' => 'pve2']));
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $placer = app(NodePlacer::class);
        $this->node->refresh();
        $expected = 400 * 1024 * (float) $this->node->disk_overcommit - $this->server->disk_mib;
        $this->assertSame($expected, $placer->freeDiskMib($this->ssd, $this->node));
        $this->assertSame($expected, $placer->preloadStorageFreeMib(collect([$this->node->refresh()]))[$this->ssd->id]);
        $task->forceFill(['input' => [...$task->input, 'storage_id' => $here->id]])->save();

        $expected = 400 * 1024 * (float) $there->node->disk_overcommit - $this->server->disk_mib;
        $this->assertSame($expected, $placer->freeDiskMib($there, $there->node));
        $this->assertSame($expected, $placer->preloadStorageFreeMib(collect([$there->node]))[$there->id]);

        $queuedTo = new \ReflectionMethod(DiskMover::class, 'queuedTo');

        $this->assertSame($this->server->disk_mib, $queuedTo->invoke(null, $there));
        $this->assertSame(0, $queuedTo->invoke(null, $this->ssd));
    }

    public function test_incoming_unrecorded_moves_reserve_target_disk_capacity(): void
    {
        $other = $this->addNode('pve2');
        $incoming = Server::factory()->create([
            'node_id' => $other->id, 'cluster_id' => $this->cluster->id,
            'location_id' => $this->cluster->location_id, 'storage_id' => $other->storages()->firstOrFail()->id,
            'status' => ServerStatus::Active, 'disk_mib' => 8192,
        ]);
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $incoming->id, 'kind' => ServerMoveKind::Node,
            'status' => ServerMoveStatus::Running,
            'source_location_id' => $incoming->location_id, 'source_cluster_id' => $incoming->cluster_id,
            'source_node_id' => $other->id, 'source_storage_id' => $incoming->storage_id, 'source_vmid' => $incoming->vmid,
            'target_location_id' => $incoming->location_id, 'target_cluster_id' => $incoming->cluster_id,
            'target_node_id' => $this->node->id, 'target_storage_id' => $this->ssd->id, 'target_vmid' => $incoming->vmid,
        ])->save();

        $queuedTo = new \ReflectionMethod(DiskMover::class, 'queuedTo');
        $this->assertSame(8192, $queuedTo->invoke(null, $this->ssd));
        $move->forceFill(['recorded_at' => now()])->save();
        $this->assertSame(0, $queuedTo->invoke(null, $this->ssd));
    }

    public function test_pending_creates_reserve_target_disk_capacity(): void
    {
        $pending = Server::factory()->create([
            'node_id' => $this->node->id,
            'cluster_id' => $this->cluster->id,
            'location_id' => $this->cluster->location_id,
            'storage_id' => $this->ssd->id,
            'status' => ServerStatus::Pending,
            'disk_mib' => 4096,
        ]);

        $queuedTo = new \ReflectionMethod(DiskMover::class, 'queuedTo');
        $this->assertSame(4096, $queuedTo->invoke(null, $this->ssd));
        $pending->forceFill(['status' => ServerStatus::Active])->save();
        $this->assertSame(0, $queuedTo->invoke(null, $this->ssd));
    }

    public function test_termination_deletes_old_copies_a_disk_move_left()
    {
        app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $this->assertNotNull($this->server->refresh()->stale_volumes);

        app(TaskRunner::class)->start($this->server, TaskType::Terminate, $this->admin);

        $this->assertSame(ServerStatus::Terminated, $this->server->refresh()->status);
        $this->assertNull($this->server->stale_volumes);
        $this->assertSame([], $this->proxmox->leftoverVolumes['local-lvm']);
    }

    public function test_a_disk_already_on_the_target_is_not_moved_again()
    {
        foreach (['scsi0', 'ide2'] as $key) {
            $this->proxmox->vms[$this->server->vmid]['config'][$key] = (string) preg_replace('/^[^:]+:/', 'fast-ssd:', (string) $this->proxmox->vms[$this->server->vmid]['config'][$key]);
        }

        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    public function test_a_running_server_with_a_tpm_is_refused_before_any_disk_moves(): void
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['tpmstate0'] = "local-lvm:vm-{$vmid}-disk-2,size=4M,version=v2.0";
        $mover = app(DiskMover::class);

        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));
        $this->assertSame([], $this->proxmox->diskMoves);

        $this->proxmox->vms[$vmid]['status'] = 'stopped';
        $task = $mover->move($this->server, $this->ssd, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertStringStartsWith('fast-ssd:', (string) $this->proxmox->vms[$vmid]['config']['tpmstate0']);
    }

    public function test_moves_are_refused_where_they_cannot_work()
    {
        $mover = app(DiskMover::class);

        // Not to the storage it is on, nor to one of another node or without room.
        $this->assertRefused(fn () => $mover->move($this->server, $this->storage, $this->admin));
        $other = $this->addNode('pve2')->storages()->sole();
        $this->assertRefused(fn () => $mover->move($this->server, $other, $this->admin));
        $this->ssd->forceFill(['used_bytes' => 399 * 1024 ** 3])->save();
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));
        $this->ssd->forceFill(['used_bytes' => 0])->save();

        // Proxmox would keep the old disk for the snapshots.
        $snapshot = Snapshot::query()->forceCreate(['server_id' => $this->server->id, 'name' => 'pmxone']);
        $this->assertNotNull(DiskMover::unavailable($this->server));
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));
        $snapshot->delete();

        $this->server->forceFill(['status' => ServerStatus::Suspended])->save();
        $this->assertRefused(fn () => $mover->move($this->server, $this->ssd, $this->admin));

        $this->assertSame([], $this->proxmox->diskMoves);
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::MoveDisk)->count());
    }

    public function test_the_form_refuses_a_storage_of_another_node()
    {
        $other = $this->addNode('pve2')->storages()->sole();

        $this->actingAs($this->admin)
            ->post(route('admin.servers.disk-move', $this->server), ['storage' => $other->id])
            ->assertSessionHasErrors('storage');
    }

    public function test_iso_files_containing_cloudinit_are_not_classified_as_cloud_init_drives()
    {
        $volumes = MoveDiskPipeline::volumes([
            'scsi0' => 'local-lvm:vm-100-disk-0,size=40G',
            'ide0' => 'local:iso/cloudinit-tools.iso,media=cdrom',
            'ide1' => 'local:iso/cloudinit.iso,media=cdrom',
            'ide2' => 'local-lvm:vm-100-cloudinit,media=cdrom',
            'ide3' => 'local:iso/installer.iso,media=cdrom',
        ]);

        $this->assertSame([
            'scsi0' => 'local-lvm:vm-100-disk-0',
            'ide2' => 'local-lvm:vm-100-cloudinit',
        ], $volumes);

        $this->assertTrue(MoveDiskPipeline::isCloudInit('local-lvm:vm-100-cloudinit,media=cdrom'));
        $this->assertTrue(MoveDiskPipeline::isCloudInit('nfs:100/vm-100-cloudinit.qcow2,media=cdrom'));
        $this->assertFalse(MoveDiskPipeline::isCloudInit('local:iso/cloudinit-tools.iso,media=cdrom'));
        $this->assertFalse(MoveDiskPipeline::isCloudInit('cloudinit-store:vm-100-disk-0'));
    }

    public function test_multi_disk_move_refuses_target_without_room_for_all_disks_and_reserves_total_size()
    {
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "local-lvm:vm-{$vmid}-disk-0,size=40G";
        $this->proxmox->vms[$vmid]['config']['scsi1'] = "local-lvm:vm-{$vmid}-disk-1,size=80G";

        // 50 GiB free is enough for 40 GiB boot disk alone, but not for 40 + 80 = 120 GiB.
        $this->ssd->forceFill(['total_bytes' => 50 * 1024 ** 3, 'used_bytes' => 0])->save();
        $this->assertRefused(fn () => app(DiskMover::class)->move($this->server, $this->ssd, $this->admin));

        // 150 GiB free fits both disks and records the combined 120 GiB reservation.
        Queue::fake([RunServerTask::class]);
        $this->ssd->forceFill(['total_bytes' => 150 * 1024 ** 3, 'used_bytes' => 0])->save();
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $this->assertSame(120 * 1024, $task->input['required_mib']);

        // Disk already on the target is excluded from requiredMib.
        $this->assertSame(40 * 1024, MoveDiskPipeline::requiredMib([
            'scsi0' => "local-lvm:vm-{$vmid}-disk-0,size=40G",
            'scsi1' => "fast-ssd:vm-{$vmid}-disk-1,size=80G",
        ], 'fast-ssd', $this->server->disk_mib));
    }

    public function test_still_running_stops_active_qmmove_when_start_unknown_is_set()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $upid = "UPID:{$this->node->name}:00000001:00000001:00000001:qmmove:{$this->server->vmid}:root@pam:";
        $this->proxmox->activeTasks[$this->server->vmid] = [$upid];
        $task->forceFill([
            'status' => TaskStatus::Running,
            'stage' => 'move',
            'stage_state' => ['queue' => ['scsi0'], 'start_unknown' => true],
        ])->save();

        $this->assertTrue(app(MoveDiskPipeline::class)->stillRunning($task->refresh()));
        $this->assertSame($upid, $task->refresh()->stageValue('upid'));
        $this->assertNull($task->stageValue('start_unknown'));
        Queue::assertPushed(StopProxmoxTask::class, fn (StopProxmoxTask $job) => $job->upid === $upid);
    }

    public function test_start_unknown_fails_when_the_tpm_state_did_not_move(): void
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "fast-ssd:vm-{$vmid}-disk-0,size=40G";
        $this->proxmox->vms[$vmid]['config']['tpmstate0'] = "local-lvm:vm-{$vmid}-disk-1,size=4M";
        $task->forceFill([
            'status' => TaskStatus::Running,
            'dispatch' => 1,
            'stage' => 'move',
            'stage_state' => ['queue' => ['tpmstate0'], 'from' => "local-lvm:vm-{$vmid}-disk-1", 'start_unknown' => true],
        ])->save();

        $job = new RunServerTask($task->refresh(), 1);
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertStringContainsString('tpmstate0', (string) $task->error);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
        $this->assertSame([], $this->proxmox->diskMoves);
    }

    public function test_the_record_stage_rejects_an_attached_disk_left_on_the_source(): void
    {
        Queue::fake([RunServerTask::class]);
        $task = app(DiskMover::class)->move($this->server, $this->ssd, $this->admin);
        $vmid = $this->server->vmid;
        $this->proxmox->vms[$vmid]['config']['scsi0'] = "fast-ssd:vm-{$vmid}-disk-0,size=40G";
        $task->forceFill(['stage' => 'record', 'dispatch' => 1, 'status' => TaskStatus::Running])->save();

        $job = new RunServerTask($task->refresh(), 1);
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertStringContainsString('ide2', (string) $task->error);
        $this->assertSame($this->ssd->id, $this->server->refresh()->storage_id);
    }

    private function assertRefused(callable $move): void
    {
        try {
            $move();
        } catch (ProvisioningException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The move was not refused.');
    }
}
