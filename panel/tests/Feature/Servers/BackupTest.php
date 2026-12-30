<?php

namespace Tests\Feature\Servers;

use App\Domain\Backups\BackupNotRestorable;
use App\Domain\Backups\BackupSlotsFull;
use App\Domain\Backups\BackupsUnavailable;
use App\Domain\Backups\ServerBackups;
use App\Domain\Backups\ServerSnapshots;
use App\Domain\Servers\ServerReinstaller;
use App\Enums\AppInstallationStatus;
use App\Enums\BackupKind;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\DeleteBackupVolume;
use App\Jobs\RunServerTask;
use App\Jobs\StopProxmoxTask;
use App\Models\AppInstallation;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\ErrorGroup;
use App\Models\OsTemplate;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Pipelines\CreateBackupPipeline;
use App\Provisioning\ServerCreator;
use App\Provisioning\TaskFailer;
use App\Provisioning\TaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Backups of a server (docs/adr/0051 §4): taken with vzdump to a storage
 * marked for backups, restored with the panel's state written back
 * afterwards, and deleted.
 */
class BackupTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private Server $server;

    private User $admin;

    private Storage $backupStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildInfrastructure();
        $this->package->forceFill(['snapshot_slots' => 1, 'backup_slots' => 2])->save();
        $this->backupStorage = $this->addBackupStorage('backup-nfs', shared: true, freeGib: 800);
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000)->install();
        $this->server = app(ServerCreator::class)->create($this->order())->refresh();
        $this->admin = User::factory()->withTwoFactor()->create();
    }

    private function addBackupStorage(string $name, bool $shared, int $freeGib, string $type = 'nfs', bool $use = true): Storage
    {
        return $this->node->storages()->forceCreate([
            'name' => $name,
            'type' => $type,
            'content' => ['backup', 'iso'],
            'is_shared' => $shared,
            'is_available' => true,
            'use_for_servers' => false,
            'use_for_backups' => $use,
            'total_bytes' => 1000 * 1024 ** 3,
            'used_bytes' => (1000 - $freeGib) * 1024 ** 3,
        ]);
    }

    private function backups(): ServerBackups
    {
        return app(ServerBackups::class);
    }

    private function take(?string $label = 'before upgrade'): Task
    {
        $task = $this->backups()->take($this->server, $label, $this->admin, '127.0.0.1')->refresh();
        $this->server->refresh();

        return $task;
    }

    private function vm(): array
    {
        return $this->proxmox->vms[$this->server->vmid];
    }

    public function test_a_backup_is_taken_in_snapshot_mode_and_listed()
    {
        $task = $this->take();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(['backup', 'record_backup'], array_column($task->steps, 'key'));

        $backup = Backup::query()->sole();
        $this->assertSame('before upgrade', $backup->label);
        $this->assertSame(BackupKind::Manual, $backup->kind);
        $this->assertSame('backup-nfs', $backup->storage);
        $this->assertSame($this->proxmox->backupVolumes['backup-nfs'][0]['volid'], $backup->volume);
        $this->assertSame(1024 ** 3, $backup->size_bytes);
        $this->assertSame($this->server->os_template_id, $backup->os_template_id);
        $this->assertSame($this->server->hostname, $backup->hostname);
        $this->assertSame($this->node->id, $backup->node_id);
        $this->assertSame($this->server->vmid, $backup->vmid);

        $vzdump = $this->proxmox->vzdumps[0];
        $this->assertSame('snapshot', $vzdump['mode'], 'The server keeps running.');
        $this->assertSame('zstd', $vzdump['compress']);
        $this->assertSame('0', (string) $vzdump['remove'], 'The panel prunes, not Proxmox.');
        $this->assertSame(CreateBackupPipeline::notes($this->server, $backup->uuid), $vzdump['notes-template']);

        $this->assertSame([[
            'downloadable' => false, // Its storage has no reader (ADR 0074 §3).
            'exportable' => false,
            'download_unavailable_reason' => 'backup_export_unavailable',
            'id' => $backup->uuid,
            'kind' => 'manual',
            'label' => 'before upgrade',
            'size_bytes' => 1024 ** 3,
            'os_template' => $this->osTemplate->name,
            'created_at' => $backup->created_at?->toIso8601String(),
            'restorable' => true,
            'unrestorable_reason' => null,
        ]], ServerBackups::describe($this->server));
        $this->assertTrue(AuditLog::query()->where('action', 'server.backup_requested')->exists());
    }

    public function test_a_backup_does_not_link_an_archive_from_a_previous_owner_of_the_vmid()
    {
        $previous = Server::factory()->for($this->node)->create([
            'vmid' => $this->server->vmid,
            'status' => 'terminated',
        ]);
        $archive = [
            'volid' => "backup-nfs:backup/vzdump-qemu-{$previous->vmid}-previous.vma.zst",
            'vmid' => $previous->vmid,
            'node' => $this->node->name,
            'size' => 1024 ** 3,
            'ctime' => now()->getTimestamp(),
            'notes' => CreateBackupPipeline::notes($previous, (string) Str::uuid()),
        ];
        $this->proxmox->backupVolumes['backup-nfs'] = [$archive];

        Queue::fake([RunServerTask::class]);
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        // vzdump finished, but no archive with this task's UUID was returned.
        $task->forceFill(['stage' => 'record'])->save();
        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        app()->call([$job->withFakeQueueInteractions(), 'handle']);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame('No Proxmox archive matches this backup. No archive was linked to the server.', $task->error);
        $this->assertDatabaseCount('backups', 0);
        $this->assertSame([$archive], $this->proxmox->backupVolumes['backup-nfs']);
    }

    public function test_the_backup_goes_to_the_reachable_storage_with_the_most_room()
    {
        $this->addBackupStorage('pbs', shared: true, freeGib: 900, type: 'pbs');
        $this->addBackupStorage('roomy-but-off', shared: true, freeGib: 990, use: false);
        $this->node->storages()->where('name', 'local-lvm')->update(['use_for_backups' => true]);

        $this->assertSame('pbs', ServerBackups::storageFor($this->server)?->name, 'Only storages taking backups count.');

        $task = $this->take();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('pbs', $this->proxmox->vzdumps[0]['storage']);
        $this->assertArrayNotHasKey('compress', $this->proxmox->vzdumps[0], 'Proxmox Backup Server compresses on its own.');
    }

    public function test_a_server_takes_no_more_backups_than_its_slots()
    {
        $this->take('one');
        $this->take('two');

        $this->expectException(BackupSlotsFull::class);
        $this->take('three');
    }

    public function test_a_server_without_slots_or_backup_storage_takes_none()
    {
        $this->server->forceFill(['backup_slots' => 0])->save();
        $this->assertSame('backups_not_supported', ServerBackups::unavailable($this->server)?->error);

        $this->server->forceFill(['backup_slots' => 2])->save();
        $this->backupStorage->forceFill(['use_for_backups' => false])->save();
        $this->assertSame('No storage that this server\'s node reaches is marked for backups.', ServerBackups::unavailable($this->server)?->translatedMessage());

        try {
            $this->take();
            $this->fail('The backup was queued.');
        } catch (BackupsUnavailable $e) {
            $this->assertSame('no_backup_storage', $e->error);
        }

        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::CreateBackup)->count());
    }

    public function test_a_failed_backup_is_not_listed()
    {
        $this->proxmox->failBackup = 'job errors';

        $task = $this->take();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertStringEndsWith('failed: job errors', (string) $task->error);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_failed_backup_says_what_its_log_says()
    {
        $this->proxmox->failBackup = 'job errors';
        $this->proxmox->taskLog = [
            'INFO: starting new backup job',
            'zstd: error 70 : Write error : cannot write block : No space left on device ',
            'ERROR: vma_queue_write: write error - Broken pipe',
            'ERROR: Backup of VM 100 failed - vma_queue_write: write error - Broken pipe',
            'INFO: Backup job finished with errors',
            'TASK ERROR: job errors',
        ];

        $task = $this->take();

        $this->assertStringEndsWith('failed: Backup of VM 100 failed - vma_queue_write: write error - Broken pipe; No space left on device', (string) $task->error);
        $this->assertSame('storage_full', ErrorGroup::query()->sole()->code);
    }

    public function test_a_restore_brings_back_the_backup_and_writes_the_panels_state_again()
    {
        $this->take();
        $backup = Backup::query()->sole();
        $app = AppInstallation::factory()->for($this->server)->create(['status' => AppInstallationStatus::Installed, 'created_at' => now()->addMinute()]);
        app(ServerSnapshots::class)->take($this->server, 'later', $this->admin, null);
        $this->assertSame(1, Snapshot::query()->count());

        // After the backup the server got more CPU, another system and a new password, and someone changed the VM by hand.
        $other = OsTemplate::factory()->create();
        $this->server->forceFill(['cpu_cores' => 4, 'os_template_id' => $other->id, 'root_password' => 'Secret-password-1', 'root_password_unrevealed' => true])->save();
        $this->proxmox->vms[$this->server->vmid]['ipset'] = [...($this->vm()['ipset'] ?? []), '198.51.100.99'];
        $this->proxmox->backupVolumes['backup-nfs'][0]['vm']['ipset'] = [...($this->vm()['ipset'] ?? [])];

        $this->travel(2)->minutes();
        $task = $this->backups()->restore($this->server->refresh(), $backup, $this->admin, '127.0.0.1')->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $restore = collect($this->proxmox->writes)->first(fn (array $write) => $write['path'] === '/nodes/pve1/qemu');
        $this->assertSame($backup->volume, $restore['data']['archive']);
        $this->assertSame('1', (string) $restore['data']['force']);
        $this->assertSame('0', (string) $restore['data']['unique'], 'The MAC address stays.');
        $this->assertSame('local-lvm', $restore['data']['storage']);

        $this->assertSame(4, (int) $this->vm()['config']['cores'], 'The panel\'s resources, not the backup\'s.');
        $this->assertNotContains('198.51.100.99', $this->vm()['ipset'], 'Exactly the server\'s addresses.');
        $this->assertStringContainsString("Server {$this->server->uuid}", (string) $this->vm()['config']['description']);
        $this->assertSame('running', $this->vm()['status'], 'Started again: it was running.');
        $steps = ['stop', 'restore', 'configure', 'resize', 'firewall', 'start', 'wait_agent', 'guest_addresses', 'guest_hostname', 'guest_ssh_keys', 'verify'];
        $this->assertSame($steps, array_values(array_intersect(array_column($task->steps, 'key'), $steps)));

        $server = $this->server->refresh();
        $this->assertSame($this->osTemplate->id, $server->os_template_id, 'The backup\'s system.');
        $this->assertNull($server->root_password, 'The guest has the password of the backup\'s time.');
        $this->assertFalse($server->root_password_unrevealed);
        $this->assertFalse($server->guest_refresh_pending);
        $this->assertNotNull($server->verification, 'Checked from inside afterwards.');
        $this->assertNull(collect($task->steps)->firstWhere('key', 'verify')['message'], 'Every check passed.');
        $this->assertSame(AppInstallationStatus::Removed, $app->refresh()->status, 'Installed after the backup: gone.');
        $this->assertSame(0, Snapshot::query()->count(), 'The restore replaced the disks and their snapshots.');
        $this->assertTrue(Backup::query()->exists(), 'The backup stays.');
        $this->assertTrue(AuditLog::query()->where('action', 'server.backup_restore_requested')->exists());
    }

    public function test_a_restore_that_passes_its_deadline_is_polled_and_reconciled(): void
    {
        $this->backups()->take($this->server, null, $this->admin, null);
        app(ServerSnapshots::class)->take($this->server, 'later', $this->admin, null);
        Queue::fake([RunServerTask::class]);
        $this->proxmox->runningPolls['qmrestore'] = 2;

        $task = $this->backups()->restore($this->server->refresh(), Backup::query()->sole(), $this->admin, null);
        $work = function (int $dispatch) use ($task): void {
            $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task) && $job->dispatch === $dispatch)->sole();
            $job = unserialize(serialize($job));
            $job->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
        };
        $work(0);
        $task->refresh();
        $this->assertSame('restore', $task->stage);
        $task->forceFill(['deadline_at' => now()->subMinute()])->save();
        $task->rememberForStage(['upid_deadline' => now()->subMinute()->timestamp]);
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 1;
        $work(1);
        $this->assertSame(TaskStatus::Running, $task->refresh()->status);

        $work(2);
        $this->assertSame(TaskStatus::Running, $task->refresh()->status);
        $this->assertFalse(app(TaskFailer::class)->canAbandon($task));
        $this->assertSame(1, Snapshot::query()->count());

        $work(3);
        $this->assertSame(TaskStatus::Succeeded, $task->refresh()->status, (string) $task->error);
        $this->assertSame(0, Snapshot::query()->count());
        $this->assertCount(1, $this->proxmox->restores);
    }

    public function test_a_stopped_server_stays_stopped_after_a_restore()
    {
        $this->take();
        $this->proxmox->vms[$this->server->vmid]['status'] = 'stopped';
        $this->assertNotNull($this->server->refresh()->verification, 'Checked after its creation.');

        $task = $this->backups()->restore($this->server, Backup::query()->sole(), $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame('stopped', $this->vm()['status']);
        $this->assertNotContains('guest_addresses', array_column($task->steps, 'key'));
        $this->assertNotContains('verify', array_column($task->steps, 'key'));
        $this->assertNull($this->server->refresh()->verification, 'The checks of the disk before the restore are gone.');
        $this->assertTrue($this->server->refresh()->guest_refresh_pending, 'Its addresses, hostname and keys wait for the next start.');
    }

    public function test_a_restore_after_one_that_left_no_vm_restores_it_from_scratch()
    {
        $this->take();
        // An earlier restore failed after Proxmox had deleted the VM.
        unset($this->proxmox->vms[$this->server->vmid]);

        $task = $this->backups()->restore($this->server, Backup::query()->sole(), $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $restore = collect($this->proxmox->writes)->first(fn (array $write) => $write['path'] === '/nodes/pve1/qemu');
        $this->assertSame('proxmotion', $restore['data']['pool'], 'Back into the resource pool.');
        $this->assertSame('proxmotion', $this->vm()['pool']);
        $this->assertSame('stopped', $this->vm()['status'], 'It did not run before.');
    }

    public function test_a_disk_smaller_than_the_server_is_grown_and_grown_in_the_guest()
    {
        $this->take();
        $this->proxmox->backupVolumes['backup-nfs'][0]['vm']['config']['scsi0'] = (string) preg_replace('/size=\d+M/', 'size=10240M', (string) $this->vm()['config']['scsi0']);

        $task = $this->backups()->restore($this->server, Backup::query()->sole(), $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertStringContainsString('size=40960M', (string) $this->vm()['config']['scsi0']);
        $this->assertTrue($task->input['grown']);
        $this->assertContains('guest_disk', array_column($task->steps, 'key'));
    }

    public function test_a_failed_restore_leaves_the_server_in_error_until_it_is_retried()
    {
        $this->take();
        $backup = Backup::query()->sole();
        $this->proxmox->failBackup = 'unable to restore VM - disk write error';

        $task = $this->backups()->restore($this->server, $backup, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame(ServerStatus::Error, $this->server->refresh()->status, 'Its disk is in no known state.');

        $this->proxmox->failBackup = null;
        $this->actingAs($this->admin)->post(route('admin.servers.retry', $this->server))->assertSessionHasNoErrors();

        $retry = $this->server->tasks()->latest('id')->firstOrFail();
        $this->assertSame(TaskType::RestoreBackup, $retry->type);
        $this->assertSame(TaskStatus::Succeeded, $retry->status, (string) $retry->error);
        $this->assertSame($backup->uuid, $retry->input['backup']);
        $this->assertSame(ServerStatus::Active, $this->server->refresh()->status);
    }

    public function test_a_restore_that_fails_before_the_disk_is_touched_keeps_the_server_active()
    {
        $this->take();
        $this->proxmox->vms[$this->server->vmid]['status'] = 'stopped';
        app(TaskFailer::class)->fail($this->server->tasks()->forceCreate(['type' => TaskType::RestoreBackup, 'status' => TaskStatus::Running, 'steps' => []]), 'unreachable');

        $this->assertSame(ServerStatus::Active, $this->server->refresh()->status);
    }

    public function test_no_restore_while_an_app_script_runs()
    {
        $this->take();
        AppInstallation::factory()->for($this->server)->create(['status' => AppInstallationStatus::Installing]);

        $this->expectExceptionMessage('An app script is running on this server: wait until it has finished, or cancel it.');
        $this->backups()->restore($this->server, Backup::query()->sole(), $this->admin, null);
    }

    public function test_a_backup_the_servers_node_cannot_reach_is_not_restorable()
    {
        $this->backupStorage->forceFill(['is_shared' => false])->save();
        $this->take();
        $backup = Backup::query()->sole();

        // The server moved to another node, which has a storage of the same name of its own.
        $other = $this->addNode('pve2');
        $other->storages()->forceCreate([...$this->backupStorage->only(['name', 'type', 'content', 'is_available', 'use_for_backups']), 'is_shared' => false]);
        $this->server->forceFill(['node_id' => $other->id])->save();

        $this->assertSame('The server\'s node cannot reach the storage of this backup.', ServerBackups::describe($this->server->refresh())[0]['unrestorable_reason']);
        $this->assertFalse(ServerBackups::describe($this->server)[0]['restorable']);

        try {
            $this->backups()->restore($this->server, $backup, $this->admin, null);
            $this->fail('The restore was queued.');
        } catch (BackupNotRestorable $e) {
            $this->assertSame('The server\'s node cannot reach the storage of this backup.', $e->getMessage());
        }
    }

    public function test_a_server_is_not_stopped_for_a_backup_on_a_storage_that_is_away()
    {
        $this->take();
        $this->backupStorage->forceFill(['is_available' => false])->save();

        $this->assertFalse(ServerBackups::describe($this->server->refresh())[0]['restorable']);
        $this->expectException(BackupNotRestorable::class);
        $this->backups()->restore($this->server, Backup::query()->sole(), $this->admin, null);
    }

    public function test_a_backup_is_deleted_also_when_proxmox_no_longer_has_it()
    {
        $this->take('one');
        $this->take('two');
        [$first, $second] = Backup::query()->orderBy('id')->get()->all();

        $task = $this->backups()->delete($this->server, $first, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame([$second->volume], array_column($this->proxmox->backupVolumes['backup-nfs'], 'volid'));

        $this->proxmox->backupVolumes['backup-nfs'] = [];
        $this->proxmox->permissions['/vms/'.$second->vmid] = ['VM.Backup'];
        $this->proxmox->permissions['/storage/'.$second->storage] = ['Datastore.Audit'];
        $task = $this->backups()->delete($this->server, $second, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(0, Backup::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'server.backup_deleted')->exists());
    }

    public function test_backups_survive_a_reinstall_and_go_with_a_termination()
    {
        $this->take();

        $reinstall = app(ServerReinstaller::class)->request($this->server, $this->osTemplate, [], $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $reinstall->status, (string) $reinstall->error);
        $this->assertSame(1, Backup::query()->count());

        // A backup taken before the reinstall can be restored after it, although
        // Proxmox 9 refuses it at first: the reinstall cloned a new VM.
        $this->proxmox->restoreIdentityMismatch = true;
        $restore = $this->backups()->restore($this->server->refresh(), Backup::query()->sole(), $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $restore->status, (string) $restore->error);
        $this->assertSame([null, '1'], array_map(fn (array $restore) => isset($restore['allow-identity-mismatch']) ? (string) $restore['allow-identity-mismatch'] : null, $this->proxmox->restores), 'Sent only when Proxmox asked for it.');
        $this->assertTrue($restore->input['allow_identity_mismatch']);

        $terminate = app(TaskRunner::class)->start($this->server->refresh(), TaskType::Terminate, $this->admin)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $terminate->status, (string) $terminate->error);
        $this->assertContains('delete_backups', array_column($terminate->steps, 'key'));
        $this->assertSame(0, Backup::query()->count());
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
    }

    public function test_an_administrator_cancels_a_running_backup()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 5;
        $task = $this->backups()->take($this->server, null, $this->admin, null);

        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $task->refresh();
        $this->assertSame(TaskStatus::Running, $task->status);
        $upid = $task->stageValue('upid');
        $this->assertIsString($upid);

        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page->where('tasks.0.can_cancel', true));

        $this->actingAs($this->admin)
            ->post(route('admin.tasks.cancel', $task))
            ->assertRedirect();

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $stop = Queue::pushed(StopProxmoxTask::class)->sole();
        $this->assertSame($upid, $stop->upid);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);
        $this->assertSame([$upid], $this->proxmox->stoppedTasks);
        $stop->assertReleased(30);

        // Once vzdump has ended, whatever it wrote for this backup is deleted.
        $this->assertNotSame([], $this->proxmox->backupVolumes['backup-nfs'] ?? []);
        $again = unserialize(serialize($stop));
        $again->withFakeQueueInteractions();
        app()->call([$again, 'handle']);
        $again->assertNotReleased();
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_backup_cancelled_just_as_vzdump_finished_leaves_no_archive_behind()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 1;
        $task = $this->backups()->take($this->server, null, $this->admin, null);

        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $this->assertSame('backup', $task->refresh()->stage);

        // vzdump has finished, but the task has not looked at it yet when the cancel lands.
        $this->proxmox->runningPolls['vzdump'] = 0;
        $this->assertTrue(app(TaskFailer::class)->cancel($task, 'Cancelled by an administrator.'));

        // The task's next run neither records nor prunes (StageRunner).
        $next = unserialize(serialize($job));
        $next->withFakeQueueInteractions();
        app()->call([$next, 'handle']);
        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame(0, Backup::query()->count());

        $stop = Queue::pushed(StopProxmoxTask::class)->sole();
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);
        $this->assertSame([], $this->proxmox->stoppedTasks, 'A finished vzdump is not stopped.');
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs'], 'Its archive is deleted.');
    }

    public function test_the_archive_of_a_recorded_backup_is_never_deleted_by_a_stop()
    {
        $task = $this->backups()->take($this->server, null, $this->admin, null)->refresh();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $backup = Backup::query()->sole();

        $upid = 'UPID:'.$this->node->name.':00000001:00000001:00000001:vzdump:'.$this->server->vmid.':root@pam:';
        $stop = new StopProxmoxTask($this->server->cluster_id, $upid, [
            'node' => $this->node->name,
            'storage' => $backup->storage,
            'vmid' => (int) $this->server->vmid,
            'uuid' => $backup->uuid,
        ]);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);

        $this->assertCount(1, $this->proxmox->backupVolumes[$backup->storage]);
        $this->assertSame(1, Backup::query()->count());
    }

    public function test_a_backup_cancelled_while_vzdump_starts_is_stopped_by_the_task()
    {
        Queue::fake([RunServerTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 5;
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        // The cancel lands before the task knows vzdump's UPID, so it has nothing to stop.
        $this->proxmox->onVzdump = fn () => $this->assertTrue(app(TaskFailer::class)->cancel($task->fresh() ?? $task, 'Cancelled by an administrator.'));

        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $task->refresh();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('Cancelled by an administrator.', $task->error);
        $this->assertCount(1, $this->proxmox->stoppedTasks, 'The task stopped the vzdump it had just started.');
        $this->assertStringContainsString(':vzdump:', $this->proxmox->stoppedTasks[0]);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_backup_cancelled_after_vzdump_finished_but_before_the_stage_moved_on_leaves_no_archive()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 0;
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        $task->forceFill(['status' => TaskStatus::Running, 'stage' => 'backup', 'started_at' => now()])->save();

        // The stage has seen vzdump finish; the cancel lands before StageRunner moves on to record.
        $this->assertNull(app(CreateBackupPipeline::class)->runStage($task, 'backup'));
        $upid = $task->refresh()->stageValue('upid');
        $this->assertIsString($upid, 'The finished UPID stays until the stage ends.');
        $this->assertTrue(app(TaskFailer::class)->cancel($task, 'Cancelled by an administrator.'));

        $stop = Queue::pushed(StopProxmoxTask::class)->sole();
        $this->assertSame($upid, $stop->upid);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_backup_cancelled_while_vzdump_starts_and_finished_at_once_leaves_no_archive()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 0;
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        $this->proxmox->onVzdump = fn () => $this->assertTrue(app(TaskFailer::class)->cancel($task->fresh() ?? $task, 'Cancelled by an administrator.'));

        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);

        // vzdump had finished at the first check; the task hands it to StopProxmoxTask all the same.
        $stop = Queue::pushed(StopProxmoxTask::class)->sole();
        $this->assertStringContainsString(':vzdump:', $stop->upid);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);
        $this->assertSame([], $this->proxmox->stoppedTasks);
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_backup_cancelled_while_vzdump_starts_still_cleans_up_when_status_check_times_out()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $this->proxmox->runningPolls['vzdump'] = 0;
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 1;
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        $this->proxmox->onVzdump = fn () => $this->assertTrue(app(TaskFailer::class)->cancel($task->fresh() ?? $task, 'Cancelled by an administrator.'));

        $job = Queue::pushed(RunServerTask::class, fn (RunServerTask $job) => $job->task->is($task))->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertSame('Cancelled by an administrator.', $task->error);

        // Even though the first status check timed out, finally scheduled StopProxmoxTask to delete the archive.
        $stop = Queue::pushed(StopProxmoxTask::class)->sole();
        $this->assertStringContainsString(':vzdump:', $stop->upid);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_a_backup_failing_while_it_prunes_stops_no_task()
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        // The UPID of a delete of an older backup, perhaps on another cluster.
        $task->forceFill([
            'status' => TaskStatus::Running,
            'stage' => 'prune',
            'stage_state' => ['pruning' => 'older', 'upid' => 'UPID:'.$this->node->name.':00000001:00000001:00000001:imgdel:'.$this->server->vmid.':root@pam:'],
        ])->save();

        app(TaskFailer::class)->fail($task, 'The task ran out of time.');

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        Queue::assertNotPushed(StopProxmoxTask::class);
    }

    public function test_a_stop_that_gives_up_on_a_vzdump_still_running_logs_a_warning()
    {
        $this->proxmox->runningPolls['vzdump'] = 100;
        Queue::fake([RunServerTask::class]);
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        $job = Queue::pushed(RunServerTask::class)->sole();
        $job = unserialize(serialize($job));
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $upid = $task->refresh()->stageValue('upid');
        $this->assertIsString($upid);

        Log::spy();
        $stop = new StopProxmoxTask($this->server->cluster_id, $upid, [
            'node' => $this->node->name,
            'storage' => 'backup-nfs',
            'vmid' => (int) $this->server->vmid,
            'uuid' => (string) $task->input['backup'],
        ]);
        $stop->withFakeQueueInteractions();
        $stop->job->attempts = $stop->tries;
        app()->call([$stop, 'handle']);

        $stop->assertNotReleased();
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'still running') && $context['upid'] === $upid && $context['backup'] === $task->input['backup'],
        );
    }

    public function test_discard_archive_matches_exact_backup_and_server_notes(): void
    {
        $uuid = '00000000-0000-4000-8000-000000000123';
        $matching = 'backup-nfs:backup/vzdump-qemu-'.$this->server->vmid.'-match.vma.zst';
        $wrongServer = 'backup-nfs:backup/vzdump-qemu-'.$this->server->vmid.'-wrong-server.vma.zst';
        $looseMatch = 'backup-nfs:backup/vzdump-qemu-'.$this->server->vmid.'-loose.vma.zst';

        $this->proxmox->backupVolumes['backup-nfs'] = [
            ['volid' => $matching, 'format' => 'vma.zst', 'size' => 1024, 'ctime' => 1, 'vmid' => (int) $this->server->vmid, 'notes' => "Proxmotion backup {$uuid} of web1.example.com (server {$this->server->uuid})", 'config' => []],
            ['volid' => $wrongServer, 'format' => 'vma.zst', 'size' => 1024, 'ctime' => 2, 'vmid' => (int) $this->server->vmid, 'notes' => "Proxmotion backup {$uuid} of other.example.com (server 00000000-0000-4000-8000-999999999999)", 'config' => []],
            ['volid' => $looseMatch, 'format' => 'vma.zst', 'size' => 1024, 'ctime' => 3, 'vmid' => (int) $this->server->vmid, 'notes' => "Manual note mentioning {$uuid}", 'config' => []],
        ];

        $upid = 'UPID:'.$this->node->name.':00000001:00000001:00000001:vzdump:'.$this->server->vmid.':root@pam:';
        $stop = new StopProxmoxTask($this->server->cluster_id, $upid, [
            'node' => $this->node->name,
            'storage' => 'backup-nfs',
            'vmid' => (int) $this->server->vmid,
            'uuid' => $uuid,
            'server_uuid' => $this->server->uuid,
        ]);
        $stop->withFakeQueueInteractions();
        app()->call([$stop, 'handle']);

        $this->assertSame([$matching], $this->proxmox->deletedBackupVolumes);
    }

    public function test_a_lock_that_a_stopped_backup_left_reaches_the_error_center()
    {
        $vmid = (int) $this->server->vmid;
        $upid = 'UPID:'.$this->node->name.':00000001:00000001:00000001:vzdump:'.$vmid.':root@pam:';
        $stop = fn () => tap(new StopProxmoxTask($this->server->cluster_id, $upid, [
            'node' => $this->node->name,
            'storage' => 'backup-nfs',
            'vmid' => $vmid,
            'uuid' => '00000000-0000-4000-8000-000000000123',
            'server_uuid' => $this->server->uuid,
        ]), function (StopProxmoxTask $job) {
            $job->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            $job->assertNotReleased();
        });

        $stop();
        $this->assertSame(0, ErrorGroup::query()->where('code', 'vm_locked')->count());

        $this->proxmox->vms[$vmid]['config']['lock'] = 'backup';
        $stop();
        $this->assertSame($this->server->uuid, ErrorGroup::query()->where('code', 'vm_locked')->sole()->subject_uuid);
    }

    public function test_a_termination_deletes_the_backups_while_the_token_can_still_reach_them()
    {
        // A pool-limited token reaches backups only through their VM, which leaves the pool
        // with its deletion: deleted afterwards, every archive stayed on its storage.
        $this->proxmox->backupsNeedTheirVm = true;
        $this->take();
        $volume = Backup::query()->sole()->volume;

        $terminate = app(TaskRunner::class)->start($this->server->refresh(), TaskType::Terminate, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $terminate->status, (string) $terminate->error);
        $this->assertSame([$volume], $this->proxmox->deletedBackupVolumes);
        $this->assertSame([], $this->proxmox->backupVolumes['backup-nfs']);
        $this->assertSame(0, Backup::query()->count());
        $keys = array_column($terminate->steps, 'key');
        $this->assertLessThan(array_search('destroy', $keys, true), array_search('delete_backups', $keys, true), 'Deleted before the VM.');
    }

    public function test_a_backup_that_cannot_be_deleted_does_not_hold_up_a_termination()
    {
        $this->take();
        $this->proxmox->failBackup = 'storage backup-nfs is not online';

        $terminate = app(TaskRunner::class)->start($this->server, TaskType::Terminate, $this->admin)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $terminate->status, (string) $terminate->error);
        $this->assertSame('terminated', $this->server->refresh()->status->value);
        $this->assertSame(1, Backup::query()->count(), 'Kept, so it can be found and removed by hand.');
    }

    public function test_a_backup_vzdump_has_finished_cannot_be_cancelled_any_more()
    {
        Queue::fake([RunServerTask::class]);
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        // vzdump has finished; recording it waits for the next run.
        $task->forceFill(['status' => TaskStatus::Running, 'stage' => 'record', 'stage_state' => null])->save();

        $this->assertFalse(app(TaskFailer::class)->canCancel($task));
        $this->assertFalse(app(TaskFailer::class)->cancel($task, 'Cancelled by an administrator.'));
        $this->assertSame(TaskStatus::Running, $task->refresh()->status);
    }

    public function test_a_backup_on_shared_storage_is_deleted_through_an_online_node()
    {
        $this->take();
        $backup = Backup::query()->sole();
        $other = $this->addNode('pve2');
        $other->forceFill(['status' => NodeStatus::Online])->save();
        $other->storages()->forceCreate([...$this->backupStorage->only(['name', 'type', 'content', 'is_available', 'use_for_backups']), 'is_shared' => true]);
        // The backup's own node is down: the shared storage is the same from pve2.
        $this->node->forceFill(['status' => NodeStatus::Offline])->save();

        $task = $this->backups()->delete($this->server, $backup, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame(0, Backup::query()->count());
        $deletes = array_values(array_filter($this->proxmox->writePaths(), fn (string $path) => str_starts_with($path, 'DELETE ') && str_contains($path, '/storage/backup-nfs/content/')));
        $this->assertCount(1, $deletes);
        $this->assertStringStartsWith('DELETE /nodes/pve2/', $deletes[0]);
    }

    public function test_a_backup_on_the_storage_of_a_node_that_is_gone_is_not_deleted_from_another_node()
    {
        $this->backupStorage->forceFill(['is_shared' => false])->save();
        $this->take();
        $backup = Backup::query()->sole();
        // Its node left the panel; another node has a storage of the same name, its own.
        $other = $this->addNode('pve2');
        $other->storages()->forceCreate([...$this->backupStorage->only(['name', 'type', 'content', 'is_available', 'use_for_backups']), 'is_shared' => false]);
        $backup->forceFill(['node_id' => null])->save();

        $task = $this->backups()->delete($this->server, $backup, $this->admin, null)->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertTrue(Backup::query()->exists(), 'Its row stays while its file may still be there.');
    }

    public function test_administrators_take_restore_and_delete_backups_on_the_server_page()
    {
        $this->actingAs($this->admin)
            ->post(route('admin.servers.backups.store', $this->server), ['label' => 'Before the upgrade'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $backup = Backup::query()->sole();

        $this->actingAs($this->admin)
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('backups.slots', 2)
                ->where('backups.unavailable', null)
                ->where('backups.storage', 'backup-nfs')
                ->where('backups.items.0.label', 'Before the upgrade')
                ->where('backups.items.0.storage', 'backup-nfs'));

        $this->actingAs($this->admin)
            ->post(route('admin.servers.backups.restore', [$this->server, $backup]), ['confirm_hostname' => 'wrong.example.com'])
            ->assertSessionHasErrors('confirm_hostname');
        $this->assertSame(0, $this->server->tasks()->where('type', TaskType::RestoreBackup)->count());

        $this->actingAs($this->admin)
            ->post(route('admin.servers.backups.restore', [$this->server, $backup]), ['confirm_hostname' => strtoupper($this->server->hostname)])
            ->assertSessionHasNoErrors();
        $this->assertSame(TaskStatus::Succeeded, $this->server->tasks()->where('type', TaskType::RestoreBackup)->sole()->status);

        $this->actingAs($this->admin)
            ->delete(route('admin.servers.backups.destroy', [$this->server, $backup]))
            ->assertRedirect();
        $this->assertSame(0, Backup::query()->count());
    }

    public function test_storages_are_marked_for_backups_only_when_they_take_backups()
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.storages.update', $this->storage), ['use_for_backups' => true])
            ->assertSessionHasErrors('use_for_backups');
        $this->assertFalse($this->storage->refresh()->use_for_backups);
        $this->assertTrue($this->storage->use_for_servers, 'The other flag stays.');

        $this->actingAs($this->admin)
            ->patch(route('admin.storages.update', $this->backupStorage), ['use_for_backups' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->backupStorage->refresh()->use_for_backups);
    }

    public function test_backups_of_another_server_are_not_found_on_this_page()
    {
        $other = app(ServerCreator::class)->create($this->order())->refresh();
        $this->backups()->take($other, null, $this->admin, null);
        $foreign = Backup::query()->where('server_id', $other->id)->sole();

        $this->actingAs($this->admin)
            ->delete(route('admin.servers.backups.destroy', [$this->server, $foreign]))
            ->assertNotFound();
    }

    public function test_it_is_refused_while_the_server_is_not_active()
    {
        $this->server->forceFill(['status' => 'suspended'])->save();

        $this->expectException(ProvisioningException::class);
        $this->take();
    }

    public function test_retrying_a_failed_restore_of_a_running_server_whose_vm_config_is_gone_restores_from_scratch()
    {
        $this->take();
        $backup = Backup::query()->sole();
        $this->server->forceFill(['status' => 'error'])->save();
        unset($this->proxmox->vms[$this->server->vmid]);
        $this->server->tasks()->forceCreate([
            'type' => TaskType::RestoreBackup,
            'status' => TaskStatus::Failed,
            'input' => ['backup' => $backup->uuid, 'was_running' => true],
            'steps' => [],
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.servers.retry', $this->server))
            ->assertRedirect();

        $retry = $this->server->tasks()->where('type', TaskType::RestoreBackup)->latest('id')->firstOrFail();
        $this->assertSame(TaskStatus::Succeeded, $retry->status, (string) $retry->error);
        $this->assertTrue($retry->input['vm_missing'] ?? false);
        $this->assertTrue($retry->input['was_running'] ?? false);
        $this->assertArrayHasKey($this->server->vmid, $this->proxmox->vms);
    }

    public function test_a_backup_deleted_meanwhile_is_not_restored_and_the_server_keeps_running(): void
    {
        $this->take();
        $chosen = Backup::query()->sole();
        Backup::query()->delete();

        try {
            $this->backups()->restore($this->server->refresh(), $chosen, $this->admin, null);
            $this->fail('The restore was accepted.');
        } catch (ProvisioningException $e) {
            $this->assertSame('The backup no longer exists.', $e->getMessage());
        }

        $this->assertFalse(Task::query()->where('type', TaskType::RestoreBackup)->exists());
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_a_restore_goes_on_when_a_host_does_not_reach_the_node_once(): void
    {
        $this->take();
        $this->proxmox->runningPolls['qmrestore'] = 2;
        $this->proxmox->unforwarded = [
            'GET #^/nodes/[^/]+/tasks/[^/]+/status$#' => 1,
            'GET #^/nodes/[^/]+/qemu/[0-9]+/status/current$#' => 1,
        ];

        $task = $this->backups()->restore($this->server->refresh(), Backup::query()->sole(), $this->admin, null);

        $this->assertSame(TaskStatus::Succeeded, $task->refresh()->status, (string) $task->error);
        $this->assertSame([0, 0], array_values($this->proxmox->unforwarded));
        $this->assertCount(1, $this->proxmox->restores);
    }

    public function test_a_restore_queued_before_its_storage_went_away_does_not_stop_the_server(): void
    {
        $this->take();
        Queue::fake([RunServerTask::class]);
        $task = $this->backups()->restore($this->server->refresh(), Backup::query()->sole(), $this->admin, null);
        $this->backupStorage->forceFill(['is_available' => false])->save();

        app()->call([Queue::pushed(RunServerTask::class)->sole(), 'handle']);

        $this->assertSame(TaskStatus::Failed, $task->refresh()->status);
        $this->assertStringContainsString('cannot reach the storage', (string) $task->error);
        $this->assertSame('running', $this->proxmox->vms[$this->server->vmid]['status']);
    }

    public function test_a_termination_leaves_a_backup_that_is_being_downloaded(): void
    {
        $this->take();
        $backup = Backup::query()->sole();
        $pin = fn (?string $until) => DB::table('backup_exports')->where('backup_id', $backup->id)->update(['status' => $until]);
        $target = DB::table('backup_targets')->insertGetId(['uuid' => (string) Str::uuid(), 'name' => 'Copies', 'type' => 's3', 'config' => '', 'is_active' => true, 'customers' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('backup_exports')->insert([
            'uuid' => (string) Str::uuid(), 'backup_id' => $backup->id, 'server_id' => $this->server->id, 'backup_target_id' => $target,
            'status' => 'running', 'size_bytes' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(TaskRunner::class)->start($this->server->refresh(), TaskType::Terminate, $this->admin);

        $this->assertSame('terminated', $this->server->refresh()->status->value);
        $this->assertTrue($backup->exists());
        $this->assertCount(1, $this->proxmox->backupVolumes['backup-nfs']);

        // Once the copy is done, the daily deletion takes it.
        $pin('succeeded');
        $this->artisan('backups:prune')->assertSuccessful();
        $this->assertFalse($backup->exists());
    }

    public function test_a_deletion_left_in_the_queue_spares_the_backups_of_a_live_server(): void
    {
        $this->take();
        $backup = Backup::query()->sole();

        app()->call([new DeleteBackupVolume($backup->id), 'handle']);

        $this->assertTrue($backup->exists());
        $this->assertCount(1, $this->proxmox->backupVolumes['backup-nfs']);
    }

    public function test_the_archive_of_a_backup_that_could_not_be_recorded_is_looked_for(): void
    {
        Queue::fake([RunServerTask::class, StopProxmoxTask::class]);
        $task = $this->backups()->take($this->server, null, $this->admin, null);
        $upid = 'UPID:'.$this->node->name.':00000001:00000001:00000001:vzdump:'.$this->server->vmid.':root@pam:';
        $task->forceFill(['status' => TaskStatus::Running, 'stage' => 'record', 'stage_state' => null])->save();
        $task->rememberInput('vzdump', $upid);

        app(TaskFailer::class)->fail($task, 'The storage did not answer.');

        $this->assertSame($upid, Queue::pushed(StopProxmoxTask::class)->sole()->upid);
    }
}
