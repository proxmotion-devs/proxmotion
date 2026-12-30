<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Apps\AppInstallations;
use App\Domain\Apps\AppRuns;
use App\Domain\Errors\OperationErrors;
use App\Domain\Notifications\AdminNotifier;
use App\Domain\Webhooks\Webhooks;
use App\Enums\AppInstallationStatus;
use App\Enums\AppRunStatus;
use App\Enums\BackupKind;
use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Jobs\StopMoveMigration;
use App\Jobs\StopProxmoxTask;
use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ends a task as failed: by its pipeline, when its queue job failed, or by an
 * administrator for a task that is stuck. A queued or running task blocks
 * every other operation on its server (TaskRunner), so it must always end.
 */
final class TaskFailer
{
    /** Tasks an administrator may cancel while they run (canCancel()). */
    private const array CANCELLABLE = [TaskType::GuestScript, TaskType::CreateBackup];

    public function __construct(
        private readonly Webhooks $webhooks,
        private readonly AdminNotifier $notifier,
        private readonly AppInstallations $installations,
        private readonly AppRuns $runs,
    ) {}

    /**
     * @param  Throwable|null  $cause  the exception behind it, for the error center (docs/adr/0073)
     */
    public function fail(Task $task, string $message, ?Throwable $cause = null): void
    {
        $this->end($task, $message);
        $this->stopBackup($task);
        app(OperationErrors::class)->taskFailed($task, $message, $cause);
        $this->notify($task);

        if ($task->type === TaskType::CreateBackup && ($task->input['kind'] ?? null) === BackupKind::Scheduled->value) {
            $this->notifier->backupFailed($task);
        } else {
            $this->notifier->taskFailed($task);
        }
    }

    /**
     * End a task that came back with a restored panel database. What became of
     * it since is not known, so nobody is told it failed, and an archive its
     * backup wrote stays where it is.
     */
    public function interrupt(Task $task, string $message): void
    {
        $this->end($task, $message);
    }

    private function end(Task $task, string $message): void
    {
        // The pipeline may have failed while saving these models: drop what it
        // left unsaved, or the same error would stop the task from ending.
        $task->discardChanges();

        // These leave the VM half-built or half-deleted; the others leave it as it was.
        // The server goes first: should this fail, the task is still open and
        // RunServerTask::failed() ends both.
        // A restore or rollback that failed once the server's disk was being replaced
        // leaves it in no known state: in error, until it is run again (Retry).
        if ($task->type->failureBreaksServer() || self::replacedDisk($task)) {
            $task->server->discardChanges()->forceFill(['status' => ServerStatus::Error])->save();
        }

        // A suspension that failed leaves the server active: the cause and reason
        // written when it was asked for would otherwise stay on an active server
        // (and an automatic one would later be "unsuspended").
        if ($task->type === TaskType::Suspend && $task->server->status === ServerStatus::Active) {
            $task->server->forceFill(['suspension_cause' => null, 'suspension_reason' => null])->save();
        }

        $keepSecret = $task->type === TaskType::Reinstall && $task->server->guest_type === GuestType::Lxc;

        $task->forceFill([
            'status' => TaskStatus::Failed,
            'error' => $message,
            'steps' => $task->stepsClosed(),
            ...($keepSecret ? [] : ['secret' => null]),
            'finished_at' => now(),
        ]);

        if ($task->type === TaskType::Move) {
            $this->failMove($task, $message);
        } else {
            $task->save();
        }

        rescue(fn () => TaskDetails::finish($task));
        $this->failQueuedApp($task, $message);
    }

    private static function replacedDisk(Task $task): bool
    {
        return match ($task->type) {
            TaskType::RestoreBackup => $task->hasCompleted('stop'),
            TaskType::RollbackSnapshot => ($task->input['rollback_requested'] ?? false) === true,
            default => false,
        };
    }

    /**
     * A move that failed while Proxmox may still copy its VM (its migration
     * started, or may have) keeps its target VMID and addresses until
     * StopMoveMigration has found out whether the copy finished: it records
     * a finished copy (*Finish the move*), stops one still running and
     * releases them only once the VM is known not to have moved.
     */
    private function failMove(Task $task, string $message): void
    {
        // Publish the failed task and its reservations together. Dispatch only after
        // the transaction so a lost delivery can always be recovered by the sweep.
        $settling = DB::transaction(function () use ($task, $message): bool {
            $task->server()->lockForUpdate()->firstOrFail();
            $task->save();
            $move = $task->move()->lockForUpdate()->first();
            if ($move === null) {
                return false;
            }

            $settling = $move->migrated_at === null
                && $task->stage === 'migrate'
                && (is_string($task->stageValue('upid'))
                    || $task->stageValue('start_unknown') === true
                    || $task->stageValue('target_leftover') === true);

            $move->markFailed($message, $settling);

            return $settling;
        });

        if ($settling) {
            try {
                StopMoveMigration::dispatch($task->id)->afterCommit()->delay($task->stageValue('start_unknown') === true ? 30 : 0);
            } catch (Throwable $e) {
                // The scheduled sweep retries missed dispatches.
                report($e);
            }
        }
    }

    /**
     * Cancel an administrator's run of a script or a backup (see
     * canCancel()). The task ends only if it is still queued or running in
     * the database, so a run that has just finished, or a job that has just
     * started it, keeps its outcome. No "task failed" email: an
     * administrator ended it on purpose. A backup's vzdump is stopped in
     * Proxmox (StopProxmoxTask); a script stops through the job running it.
     *
     * @return bool whether it was cancelled
     */
    public function cancel(Task $task, string $message): bool
    {
        $cancelled = Task::query()
            ->whereKey($task->id)
            ->whereIn('type', self::CANCELLABLE)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            // A backup vzdump has written is recorded and pruned, not cancelled mid-retention.
            ->where(fn ($query) => $query->where('type', '!=', TaskType::CreateBackup)->orWhereNull('stage')->orWhere('stage', 'backup'))
            ->update(['status' => TaskStatus::Failed, 'error' => $message, 'secret' => null, 'finished_at' => now()]);

        if ($cancelled === 0) {
            return false;
        }

        $task->refresh();
        $task->forceFill(['steps' => $task->stepsClosed()])->save();
        rescue(fn () => TaskDetails::finish($task));
        $this->stopBackup($task);
        $this->notify($task);

        return true;
    }

    /**
     * Stop the vzdump of a backup task that ended (cancelled, failed, past
     * its deadline) and delete an archive it wrote that no backup records
     * (StopProxmoxTask). The record stage never runs once the task has
     * ended (StageRunner), so such an archive would stay on the storage
     * unknown to the panel.
     */
    private function stopBackup(Task $task): void
    {
        $upid = $task->stage === 'record' ? $task->input['vzdump'] ?? null : $task->stageValue('upid');

        // Only vzdump's: the prune stage keeps the UPID of a delete there, possibly
        // on another cluster (a backup taken before a move).
        if ($task->type !== TaskType::CreateBackup || ! in_array($task->stage, ['backup', 'record'], true) || ! is_string($upid)) {
            return;
        }

        StopProxmoxTask::forBackup($task, $upid);
    }

    /**
     * An install_app or app_run task that ends before its script started (a
     * worker that died, a job that timed out, an administrator's "Mark as
     * failed") would leave its installation or run queued. Pollers skip
     * queued ones and cancels and retries refuse them, so it would block
     * every app operation, move, rollback and restore of the server for good.
     */
    private function failQueuedApp(Task $task, string $message): void
    {
        try {
            if ($task->type === TaskType::InstallApp && is_string($task->input['installation'] ?? null)) {
                $installation = AppInstallation::query()
                    ->where('uuid', $task->input['installation'])
                    ->where('server_id', $task->server_id)
                    ->where('status', AppInstallationStatus::Queued)
                    ->first();

                if ($installation !== null) {
                    $this->installations->failed($installation, $message);
                }
            }

            if ($task->type === TaskType::AppRun && is_string($task->input['run'] ?? null)) {
                $run = AppRun::query()
                    ->with('installation')
                    ->where('uuid', $task->input['run'])
                    ->where('status', AppRunStatus::Queued)
                    ->whereHas('installation', fn ($query) => $query->where('server_id', $task->server_id))
                    ->first();

                if ($run !== null) {
                    $this->runs->failed($run, $message);
                }
            }
        } catch (Throwable $e) {
            // The task has ended; a problem with its app record is reported, never rethrown.
            report($e);
        }
    }

    /**
     * Tell the billing system that the task finished (docs/adr/0013). A
     * webhook problem never changes the task's outcome.
     */
    public function notify(Task $task): void
    {
        try {
            $this->webhooks->taskFinished($task);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * An administrator may end a task that is queued, or running without
     * progress for longer than a job may run (the worker died or lost it), or
     * past its deadline (a staged task, docs/adr/0032). Each run of a task
     * records a heartbeat, a staged task also after each stage.
     */
    public function canAbandon(Task $task): bool
    {
        if ($task->status === TaskStatus::Queued) {
            return true;
        }

        if ($task->status !== TaskStatus::Running) {
            return false;
        }

        if ($task->type === TaskType::RestoreBackup && $task->stage === 'restore' && is_string($task->stageValue('upid'))) {
            // The restore can still replace the guest after the panel gives up.
            return false;
        }

        $progress = $task->heartbeat_at ?? $task->started_at;

        return $progress === null
            || $progress->lt(now()->subSeconds(RunServerTask::TIMEOUT))
            || ($task->deadline_at !== null && $task->deadline_at->isPast());
    }

    /**
     * An administrator may cancel their run of a script (a guest_script task)
     * or a backup while it is queued or running: the task ends at once, and
     * the script is stopped inside the server (GuestScripts), the backup in
     * Proxmox (docs/adr/0051 §4). Not once vzdump has finished: the backup
     * exists then, and the task only records and prunes it.
     */
    public function canCancel(Task $task): bool
    {
        return in_array($task->type, self::CANCELLABLE, true)
            && in_array($task->status, [TaskStatus::Queued, TaskStatus::Running], true)
            && ! ($task->type === TaskType::CreateBackup && $task->stage !== null && $task->stage !== 'backup');
    }
}
