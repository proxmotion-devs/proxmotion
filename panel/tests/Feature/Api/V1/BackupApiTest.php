<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Backups\BackupSchedules;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Pipelines\CreateBackupPipeline;
use App\Provisioning\TaskPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Backups through the billing API (docs/adr/0051 §7).
 */
class BackupApiTest extends ApiTestCase
{
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->package->forceFill(['backup_slots' => 1])->save();
        $this->node->storages()->forceCreate([
            'name' => 'backup-nfs',
            'type' => 'nfs',
            'content' => ['backup'],
            'is_shared' => true,
            'is_available' => true,
            'use_for_backups' => true,
            'total_bytes' => 1000 * 1024 ** 3,
            'used_bytes' => 0,
        ]);
        $this->server = $this->provisionedServer();
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/servers/{$this->server->uuid}/backups{$suffix}";
    }

    public function test_a_backup_is_taken_listed_restored_and_deleted()
    {
        $this->api('GET', $this->url())
            ->assertOk()
            ->assertJsonPath('data.backups', [])
            ->assertJsonPath('data.replaces', null)
            ->assertJsonPath('data.slots', 1)
            ->assertJsonPath('data.unavailable_reason', null)
            ->assertJsonPath('data.schedule', 'none')
            ->assertJsonPath('data.next_scheduled_at', null);

        $this->api('POST', $this->url(), ['label' => 'Before PHP 8.4'])
            ->assertAccepted()
            ->assertJsonPath('data.type', TaskType::CreateBackup->value);

        $backup = Backup::query()->sole();
        $this->api('GET', $this->url())
            ->assertJsonPath('data.backups.0.id', $backup->uuid)
            ->assertJsonPath('data.backups.0.label', 'Before PHP 8.4')
            ->assertJsonPath('data.backups.0.kind', 'manual')
            ->assertJsonPath('data.backups.0.size_bytes', 1024 ** 3)
            ->assertJsonPath('data.backups.0.os_template', $this->osTemplate->name)
            ->assertJsonPath('data.backups.0.restorable', true)
            ->assertJsonMissingPath('data.backups.0.storage')
            ->assertJsonMissingPath('data.backups.0.volume');
        $this->assertSame($this->token->id, $this->server->tasks()->latest('id')->firstOrFail()->api_token_id);

        $this->api('POST', $this->url("/{$backup->uuid}/restore"))
            ->assertAccepted()
            ->assertJsonPath('data.type', TaskType::RestoreBackup->value);

        $this->api('DELETE', $this->url("/{$backup->uuid}"))
            ->assertAccepted()
            ->assertJsonPath('data.type', TaskType::DeleteBackup->value);
        $this->assertSame(0, Backup::query()->count());
    }

    /** Fill the slots with real scheduled tasks on the fake cluster. */
    private function scheduled(int $slots = 1): Backup
    {
        config(['proxmotion.backups.window_start' => '01:00', 'proxmotion.backups.window_end' => '06:00']);
        $this->server->forceFill(['backup_slots' => $slots, 'backup_schedule' => BackupSchedule::Daily])->save();
        for ($day = 1; $day <= $slots; $day++) {
            $this->travelTo(CarbonImmutable::create(2026, 11, $day, 5, 0, 0, 'UTC'));
            $this->assertSame(1, app(BackupSchedules::class)->queueDue(now()));
        }

        $oldest = $this->server->backups()->oldest('id')->firstOrFail();
        $oldest->forceFill(['label' => 'First copy'])->save();

        return $oldest;
    }

    public function test_full_scheduled_slots_replace_only_the_oldest_and_replay_the_task(): void
    {
        $first = $this->scheduled(2);
        $second = $this->server->backups()->latest('id')->firstOrFail();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', [
            'id' => $first->uuid,
            'label' => $first->label,
            'created_at' => $first->created_at?->toIso8601String(),
        ]);

        $headers = ['Idempotency-Key' => 'manual-backup'];
        $id = $this->api('POST', $this->url(), headers: $headers)->assertAccepted()->json('data.id');
        $this->api('POST', $this->url(), headers: $headers)->assertAccepted()
            ->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $id);

        $task = Task::query()->where('uuid', $id)->sole();
        $this->assertSame(TaskStatus::Succeeded, $task->status, (string) $task->error);
        $this->assertSame($first->uuid, $task->input['replaces']);
        $steps = ['delete_oldest_backup', 'backup', 'record_backup'];
        $this->assertSame($steps, app(TaskPlan::class)->steps($task));
        $this->assertSame($steps, array_column($task->steps, 'key'));
        $this->assertSame([$first->volume], $this->proxmox->deletedBackupVolumes);
        $this->assertModelMissing($first);
        $this->assertModelExists($second);
        $this->assertSame(1, $this->server->backups()->where('kind', BackupKind::Manual)->count());
        $audit = AuditLog::query()->where('action', 'server.backup_requested')->sole();
        $this->assertSame($first->uuid, $audit->properties['replaces']);
        $this->assertSame($first->label, $audit->properties['replaces_label']);

        // Now mixed, so even the remaining scheduled copy is protected.
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertConflict()->assertJsonPath('error', 'backup_slots_full');
        $this->assertCount(3, $this->proxmox->vzdumps);
    }

    public function test_a_free_slot_needs_no_deletion_and_a_lowered_quota_never_evicts(): void
    {
        $this->scheduled(2);
        $this->server->forceFill(['backup_slots' => 1])->save();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertConflict()->assertJsonPath('error', 'backup_slots_full');
        $this->server->forceFill(['backup_slots' => 0])->save();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertUnprocessable()->assertJsonPath('error', 'backups_not_supported');
        $this->server->forceFill(['backup_slots' => 3])->save();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertAccepted();
        $this->assertSame([], $this->proxmox->deletedBackupVolumes);
        $this->assertDatabaseCount('backups', 3);
    }

    public function test_overlapping_requests_cannot_claim_the_same_recovery_point(): void
    {
        $backup = $this->scheduled();
        Queue::fake([RunServerTask::class]);
        $this->api('POST', $this->url())->assertAccepted();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertConflict();
        $task = Task::query()->where('status', TaskStatus::Queued)->sole();
        $this->assertSame($backup->uuid, $task->input['replaces']);
        Queue::assertPushed(RunServerTask::class, 1);

        $task->forceFill(['status' => TaskStatus::Running])->save();
        $this->api('POST', $this->url())->assertConflict();
        $this->assertDatabaseCount('backups', 1);
        $this->assertSame([], $this->proxmox->deletedBackupVolumes);
    }

    public function test_manual_requests_respect_both_concurrency_limits_before_evicting(): void
    {
        $backup = $this->scheduled();
        $other = $this->provisionedServer('whmcs-1002');
        Queue::fake([RunServerTask::class]);
        $this->api('POST', "/api/v1/servers/{$other->uuid}/backups")->assertAccepted();

        config(['proxmotion.backups.per_node' => 1, 'proxmotion.backups.per_storage' => 2]);
        $this->api('POST', $this->url())->assertConflict();
        config(['proxmotion.backups.per_node' => 2, 'proxmotion.backups.per_storage' => 1]);
        $this->api('POST', $this->url())->assertConflict();
        $this->assertModelExists($backup);
        config(['proxmotion.backups.per_storage' => 2]);
        $this->api('POST', $this->url())->assertAccepted();
    }

    public function test_a_restore_or_deletion_reserves_the_backup(): void
    {
        $backup = $this->scheduled();
        Queue::fake([RunServerTask::class]);
        $this->api('POST', $this->url("/{$backup->uuid}/restore"))->assertAccepted();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertConflict();
        Task::query()->where('type', TaskType::RestoreBackup)->update(['status' => TaskStatus::Succeeded]);
        $this->api('DELETE', $this->url("/{$backup->uuid}"))->assertAccepted();
        $this->api('GET', $this->url())->assertJsonPath('data.replaces', null);
        $this->api('POST', $this->url())->assertConflict();
        $this->assertModelExists($backup);
    }

    public function test_a_failed_delete_keeps_the_row_and_never_starts_vzdump(): void
    {
        $backup = $this->scheduled();
        $this->proxmox->failBackup = 'delete failed';
        $id = $this->api('POST', $this->url())->assertAccepted()->json('data.id');
        $task = Task::query()->where('uuid', $id)->sole();
        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame('delete_oldest_backup', $task->steps[0]['key']);
        $this->assertSame('failed', $task->steps[0]['status']);
        $this->assertModelExists($backup);
        $this->assertCount(1, $this->proxmox->vzdumps);
    }

    public function test_a_lost_delete_response_is_reconciled_by_volume_before_vzdump(): void
    {
        $first = $this->scheduled(2);
        $this->proxmox->permissions['/vms/'.$first->vmid] = ['VM.Backup'];
        $this->proxmox->permissions['/storage/'.$first->storage] = ['Datastore.Audit'];
        $this->proxmox->proxyTimeouts['DELETE #/storage/backup-nfs/content/#'] = 1;
        $id = $this->api('POST', $this->url())->assertAccepted()->json('data.id');
        $this->api('GET', "/api/v1/tasks/{$id}")->assertJsonPath('data.status', 'succeeded');
        $this->assertSame([$first->volume], $this->proxmox->deletedBackupVolumes);
        $this->assertModelMissing($first);
        $this->assertDatabaseCount('backups', 2);
        $this->assertCount(3, $this->proxmox->vzdumps);
    }

    public function test_a_lost_delete_without_visibility_does_not_free_the_slot(): void
    {
        $backup = $this->scheduled();
        $this->proxmox->permissions['/vms/'.$backup->vmid] = [];
        $this->proxmox->proxyTimeouts['DELETE #/storage/backup-nfs/content/#'] = 1;
        $this->api('POST', $this->url())->assertAccepted()->assertJsonPath('data.status', 'failed');
        $this->assertSame([$backup->volume], $this->proxmox->deletedBackupVolumes);
        $this->assertCount(1, $this->proxmox->vzdumps);
        $this->assertModelExists($backup);
    }

    public function test_failed_creation_after_eviction_does_not_restore_the_old_row(): void
    {
        $old = $this->scheduled();
        $this->proxmox->onVzdump = function () use ($old): void {
            $this->assertModelMissing($old);
            $this->proxmox->failBackup = 'out of space';
        };
        $this->api('POST', $this->url())->assertAccepted()->assertJsonPath('data.status', 'failed');
        $this->assertSame([$old->volume], $this->proxmox->deletedBackupVolumes);
        $this->assertCount(2, $this->proxmox->vzdumps);
        $this->assertDatabaseCount('backups', 0);
    }

    public function test_an_interrupted_stage_polls_the_same_delete_and_replays_after_row_removal(): void
    {
        $first = $this->scheduled(2);
        Queue::fake([RunServerTask::class]);
        $this->proxmox->runningPolls['imgdel'] = 1;
        $id = $this->api('POST', $this->url())->assertAccepted()->json('data.id');
        $task = Task::query()->where('uuid', $id)->sole();
        $job = Queue::pushed(RunServerTask::class)->sole();
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $this->assertSame('delete_oldest_backup', $task->refresh()->stage);
        $this->assertIsString($task->stageValue('upid'));
        $this->assertModelExists($first);
        $this->assertCount(2, $this->proxmox->vzdumps);
        $pipeline = app(CreateBackupPipeline::class);
        $this->assertNull($pipeline->runStage($task, 'delete_oldest_backup'));
        $this->assertModelMissing($first);
        $task->forceFill(['steps' => []])->save(); // Interrupted before completing the step.
        $this->assertNull($pipeline->runStage($task->refresh(), 'delete_oldest_backup'));
        $this->assertSame([$first->volume], $this->proxmox->deletedBackupVolumes);
        $this->assertDatabaseCount('backups', 1);
    }

    public function test_the_admin_must_confirm_the_exact_scheduled_backup(): void
    {
        $first = $this->scheduled(2);
        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get(route('admin.servers.show', $this->server))
            ->assertInertia(fn (Assert $page) => $page
                ->where('backups.replaces.id', $first->uuid)
                ->where('backups.replaces.label', $first->label));
        $url = route('admin.servers.backups.store', $this->server);
        $this->post($url)->assertRedirect();
        $this->post($url, ['confirm_replacement' => $this->server->uuid])->assertRedirect();
        $this->assertSame([], $this->proxmox->deletedBackupVolumes);
        $this->post($url, ['confirm_replacement' => $first->uuid])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$first->volume], $this->proxmox->deletedBackupVolumes);
    }

    public function test_a_backup_kept_after_termination_can_be_deleted()
    {
        $this->api('POST', $this->url(), ['label' => 'Keep'])->assertAccepted();
        $backup = Backup::query()->sole();
        $this->server->forceFill(['status' => ServerStatus::Terminated])->save();

        $this->api('POST', $this->url("/{$backup->uuid}/restore"))->assertConflict();
        $this->api('DELETE', $this->url("/{$backup->uuid}"))
            ->assertAccepted()
            ->assertJsonPath('data.type', TaskType::DeleteBackup->value);
    }

    public function test_the_schedule_and_the_next_scheduled_backup_are_listed()
    {
        config(['proxmotion.backups.window_start' => '01:00', 'proxmotion.backups.window_end' => '06:00']);
        $this->package->forceFill(['backup_schedule' => BackupSchedule::Daily])->save();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 00:30', 'UTC'));

        $this->api('GET', $this->url())
            ->assertOk()
            ->assertJsonPath('data.schedule', 'daily')
            ->assertJsonPath('data.next_scheduled_at', BackupSchedules::nextAt($this->server->refresh(), now())?->toIso8601String());
        $this->api('GET', '/api/v1/packages')->assertJsonPath('data.0.backup_schedule', 'daily');

        $this->package->forceFill(['backup_schedule' => BackupSchedule::Monthly])->save();
        $this->api('GET', '/api/v1/packages')->assertJsonPath('data.0.backup_schedule', 'monthly');
        $this->api('GET', $this->url())
            ->assertJsonPath('data.schedule', 'monthly')
            ->assertJsonPath('data.next_scheduled_at', BackupSchedules::nextAt($this->server->refresh(), now())?->toIso8601String());

        // The server's own wins; none is due while none can be taken.
        $this->server->forceFill(['backup_schedule' => BackupSchedule::Weekly, 'backup_slots' => 0])->save();
        $this->api('GET', $this->url())
            ->assertJsonPath('data.schedule', 'weekly')
            ->assertJsonPath('data.next_scheduled_at', null);
    }

    public function test_full_slots_servers_without_backups_and_unreachable_backups_answer_with_a_code()
    {
        $this->api('POST', $this->url())->assertAccepted();

        $this->api('POST', $this->url())
            ->assertConflict()
            ->assertJsonPath('error', 'backup_slots_full');

        // Moved to another cluster: its backup stays where it was.
        $backup = Backup::query()->sole();
        $backup->forceFill(['cluster_id' => Cluster::factory()->for($this->location)->create()->id])->save();
        $this->api('GET', $this->url())
            ->assertJsonPath('data.backups.0.restorable', false)
            ->assertJsonPath('data.backups.0.unrestorable_reason', 'This backup is on another cluster than the server.');
        $this->api('POST', $this->url("/{$backup->uuid}/restore"))
            ->assertConflict()
            ->assertJsonPath('error', 'backup_not_restorable');

        $this->server->forceFill(['backup_slots' => 0])->save();
        $this->api('GET', $this->url())->assertJsonPath('data.unavailable_reason', 'Backups are not part of this server\'s plan.');
        $this->api('POST', $this->url())
            ->assertUnprocessable()
            ->assertJsonPath('error', 'backups_not_supported');

        $this->server->forceFill(['backup_slots' => 3])->save();
        $this->node->storages()->update(['use_for_backups' => false]);
        $this->api('POST', $this->url())
            ->assertUnprocessable()
            ->assertJsonPath('error', 'no_backup_storage');
    }

    public function test_labels_are_checked_and_backups_of_other_servers_are_not_found()
    {
        $this->api('POST', $this->url(), ['label' => "line\nbreak"])->assertUnprocessable()->assertJsonValidationErrors(['label']);
        $this->api('POST', $this->url(), ['label' => str_repeat('a', 65)])->assertUnprocessable()->assertJsonValidationErrors(['label']);

        $other = $this->provisionedServer('whmcs-1002');
        $this->api('POST', "/api/v1/servers/{$other->uuid}/backups")->assertAccepted();
        $foreign = Backup::query()->where('server_id', $other->id)->sole();

        $this->api('POST', $this->url("/{$foreign->uuid}/restore"))->assertNotFound();
        $this->api('DELETE', $this->url("/{$foreign->uuid}"))->assertNotFound();
    }

    public function test_a_failed_backup_never_names_the_storage_to_the_billing_system()
    {
        // Proxmox ends vzdump OK, but its archive is not listed on the storage.
        $this->proxmox->onRequest = function (string $method, string $path): void {
            if ($method === 'GET' && str_contains($path, '/content')) {
                $this->proxmox->backupVolumes = [];
            }
        };

        $task = $this->api('POST', $this->url(), ['label' => 'Lost'])->assertAccepted()->json('data.id');

        $error = $this->api('GET', "/api/v1/tasks/{$task}")->assertJsonPath('data.status', 'failed')->json('data.error');
        $this->assertSame('No Proxmox archive matches this backup. No archive was linked to the server.', $error);
        $this->assertStringNotContainsString('backup-nfs', (string) $error);
    }
}
