<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\ErrorRecorder;
use App\Domain\Errors\OperationErrors;
use App\Domain\Servers\GuestScripts;
use App\Domain\Servers\ServerVerifier;
use App\Domain\Usage\UsageLimits;
use App\Enums\GuestType;
use App\Enums\PowerAction;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Pipelines\AddressesPipeline;
use App\Provisioning\Pipelines\AntiSpoofingPipeline;
use App\Provisioning\Pipelines\AppRunPipeline;
use App\Provisioning\Pipelines\ChangeResourcesPipeline;
use App\Provisioning\Pipelines\CreateBackupPipeline;
use App\Provisioning\Pipelines\CreateContainerPipeline;
use App\Provisioning\Pipelines\CreateServerPipeline;
use App\Provisioning\Pipelines\DeleteBackupPipeline;
use App\Provisioning\Pipelines\FirewallPipeline;
use App\Provisioning\Pipelines\HostnamePipeline;
use App\Provisioning\Pipelines\InstallAppPipeline;
use App\Provisioning\Pipelines\MoveDiskPipeline;
use App\Provisioning\Pipelines\MoveServerPipeline;
use App\Provisioning\Pipelines\PortSpeedPipeline;
use App\Provisioning\Pipelines\PowerPipeline;
use App\Provisioning\Pipelines\ReinstallContainerPipeline;
use App\Provisioning\Pipelines\ReinstallServerPipeline;
use App\Provisioning\Pipelines\ResetPasswordPipeline;
use App\Provisioning\Pipelines\RestoreBackupPipeline;
use App\Provisioning\Pipelines\SnapshotPipeline;
use App\Provisioning\Pipelines\SshKeysPipeline;
use App\Provisioning\Pipelines\TerminateServerPipeline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\Stages\TaskDeadlineExceeded;
use App\Provisioning\TaskDetails;
use App\Provisioning\TaskFailer;
use App\Provisioning\VmOwnership;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Runs one server task. Pipelines are idempotent, so a failed task can simply
 * be started again and continues where Proxmox's state says it stopped.
 *
 * Creating, reinstalling and moving (docs/adr/0037) run in stages (docs/adr/0032): when a stage has
 * to wait, the job queues itself again with that delay ($dispatch counts
 * these runs) and the worker is free in the meantime.
 */
class RunServerTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds a task may run before the worker stops it (and an administrator may end it). */
    public const TIMEOUT = 1800;

    public int $timeout = self::TIMEOUT;

    /**
     * @param  int  $dispatch  0 for the first run; for later runs of a staged task, the task's dispatch count when it was queued
     */
    public function __construct(public Task $task, public int $dispatch = 0) {}

    public function handle(CreateServerPipeline $create, MoveServerPipeline $move, PowerPipeline $power, TerminateServerPipeline $terminate, ResetPasswordPipeline $resetPassword, ReinstallServerPipeline $reinstall, ChangeResourcesPipeline $changeResources, GuestScripts $guestScripts, AddressesPipeline $addresses, HostnamePipeline $hostname, SshKeysPipeline $sshKeys, InstallAppPipeline $installApp, AppRunPipeline $appRun, AntiSpoofingPipeline $antiSpoofing, FirewallPipeline $firewall, SnapshotPipeline $snapshots, CreateBackupPipeline $createBackup, MoveDiskPipeline $moveDisk, RestoreBackupPipeline $restoreBackup, DeleteBackupPipeline $deleteBackup, ServerVerifier $verifier, StageRunner $stages, TaskFailer $failer): void
    {
        $task = $this->task;

        if (! $this->isCurrent($task)) {
            return;
        }

        if ($this->dispatch === 0) {
            // Claimed only while still queued: an administrator may have cancelled
            // or failed it since this job read it (TaskFailer::cancel()).
            $claimed = Task::query()
                ->whereKey($task->id)
                ->where('status', TaskStatus::Queued)
                ->update(['status' => TaskStatus::Running, 'started_at' => now(), 'heartbeat_at' => now(), 'claimed_dispatch' => 0, 'dispatch_due_at' => null]);

            if ($claimed === 0) {
                return;
            }

            $task->refresh();
        } else {
            // Exclusive ownership for this continuation generation: at most one worker
            // can advance claimed_dispatch to $this->dispatch.
            $claimed = Task::query()
                ->whereKey($task->id)
                ->where('status', TaskStatus::Running)
                ->where('dispatch', $this->dispatch)
                ->where('claimed_dispatch', '<', $this->dispatch)
                ->update(['claimed_dispatch' => $this->dispatch, 'heartbeat_at' => now(), 'dispatch_due_at' => null]);

            if ($claimed === 0) {
                return;
            }

            $task->refresh();
        }

        try {
            $staged = match ($task->type) {
                TaskType::Create => $task->server->guest_type === GuestType::Lxc ? app(CreateContainerPipeline::class) : $create,
                TaskType::Reinstall => $task->server->guest_type === GuestType::Lxc ? app(ReinstallContainerPipeline::class) : $reinstall,
                TaskType::Move => $move,
                TaskType::CreateBackup => $createBackup,
                TaskType::MoveDisk => $moveDisk,
                TaskType::RestoreBackup => $restoreBackup,
                default => null,
            };

            if ($staged !== null) {
                if (! $this->runStages($task, $staged, $stages)) {
                    return;
                }
            } else {
                $this->assertOwnVm($task);
                UsageLimits::assertStillDue($task);

                match ($task->type) {
                    TaskType::Suspend => $power->suspend($task),
                    TaskType::Unsuspend => $power->unsuspend($task),
                    TaskType::Terminate => $terminate->run($task),
                    TaskType::Adopt => null,
                    TaskType::Start, TaskType::Shutdown, TaskType::Stop, TaskType::Reboot => $power->power($task, PowerAction::from($task->type->value)),
                    TaskType::ResetPassword => $resetPassword->run($task),
                    TaskType::ChangeResources => $changeResources->run($task),
                    TaskType::GuestScript => $guestScripts->runOnce($task),
                    TaskType::ChangePrimaryAddress, TaskType::ChangeAddresses => $addresses->run($task),
                    TaskType::ChangeHostname => $hostname->run($task),
                    TaskType::ChangeSshKeys => $sshKeys->run($task),
                    TaskType::InstallApp => $installApp->run($task),
                    TaskType::AppRun => $appRun->run($task),
                    TaskType::Verify => $verifier->runTask($task),
                    TaskType::EnableAntiSpoofing => $antiSpoofing->run($task),
                    TaskType::ApplyFirewall => $firewall->run($task),
                    TaskType::CreateSnapshot, TaskType::RollbackSnapshot, TaskType::DeleteSnapshot => $snapshots->run($task),
                    TaskType::DeleteBackup => $deleteBackup->run($task),
                    TaskType::Throttle, TaskType::Unthrottle => app(PortSpeedPipeline::class)->run($task),
                };
            }
        } catch (Throwable $e) {
            // An administrator may have ended the task meanwhile, or a newer dispatch replaced this one.
            $fresh = $task->fresh();

            if ($fresh !== null && $fresh->status === TaskStatus::Running && $fresh->dispatch === $this->dispatch) {
                // Recorded with its server and step, not again by report().
                app(ErrorRecorder::class)->claim($e);
                $failer->fail($task, $this->messageFor($e), $e);
            }

            return;
        }

        $updated = Task::query()
            ->whereKey($task->id)
            ->where('status', TaskStatus::Running)
            ->where('dispatch', $this->dispatch)
            ->update([
                'status' => TaskStatus::Succeeded->value,
                'finished_at' => now(),
                ...($task->type === TaskType::Reinstall && $task->server->guest_type === GuestType::Lxc ? ['secret' => null] : []),
            ]);

        if ($updated === 0) {
            return;
        }

        $task->refresh();
        rescue(fn () => TaskDetails::finish($task));
        $failer->notify($task);
        app(OperationErrors::class)->taskSucceeded($task);
    }

    /**
     * Refuse to touch a VM under the server's VMID that is not the server's
     * (App\Provisioning\VmOwnership), before every run of a task. Creating,
     * reinstalling and terminating check it themselves where they find the
     * VM; a backup's deletion does not touch the VM. The MAC address is only
     * compared before the task's first stage: a later run of a staged task
     * may follow a restore or a move that changed it.
     *
     * @throws ForeignVm
     */
    private function assertOwnVm(Task $task): void
    {
        if (in_array($task->type, [TaskType::Create, TaskType::Reinstall, TaskType::Terminate, TaskType::Adopt, TaskType::DeleteBackup], true)) {
            return;
        }

        $server = $task->server;
        $clients = app(ProxmoxClientFactory::class);

        // Migrated but not recorded yet (*Finish the move*): the VM is on the target, under the
        // target VMID; the source node may be offline and the source VMID taken again.
        $move = $task->type === TaskType::Move ? $task->move : null;

        if ($move !== null && $move->migrated_at !== null && $move->recorded_at === null) {
            $config = $clients->forCluster($move->targetCluster)->qemu($move->targetNode->name)->config($move->target_vmid);
            app(VmOwnership::class)->assertConfig($config, $server, strict: $this->firstRun($task));

            return;
        }

        app(VmOwnership::class)->assertServer($clients->forCluster($server->cluster), $server, strict: $this->firstRun($task));
    }

    /** No stage has run yet: also a run queued again because Proxmox was unreachable before the first one. */
    private function firstRun(Task $task): bool
    {
        return $this->dispatch === 0 || $task->stage === null;
    }

    /**
     * Run stages until all are done (true) or one has to wait: then queue
     * the next run with that delay (false). On the sync queue, and when the
     * job runs outside a queue, sleep and go on in place instead.
     */
    private function runStages(Task $task, StagedPipeline $pipeline, StageRunner $stages): bool
    {
        $owned = false;

        while (true) {
            try {
                if (! $owned) {
                    $this->assertOwnVm($task);
                    $owned = true;
                }

                $delay = $stages->advance($task, $pipeline);
            } catch (ProxmoxUnreachable $e) {
                // A short outage of Proxmox does not end the task (StageRunner::retryAfterUnreachable()).
                $delay = $stages->retryAfterUnreachable($task, $pipeline, $e);
            } catch (ProxmoxRequestFailed $e) {
                // A read another host could not pass on to the node: an outage like the one above.
                if (! $e->notForwarded()) {
                    throw $e;
                }

                $delay = $stages->retryAfterUnreachable($task, $pipeline, new ProxmoxUnreachable($e->getMessage(), previous: $e));
            }

            if ($delay === null) {
                return true;
            }

            if ($this->job === null || $this->job instanceof SyncJob) {
                Sleep::for($delay)->seconds();

                continue;
            }

            $next = $this->dispatch + 1;
            $advanced = Task::query()
                ->whereKey($task->id)
                ->where('status', TaskStatus::Running)
                ->where('dispatch', $this->dispatch)
                ->update(['dispatch' => $next, 'dispatch_due_at' => now()->addSeconds($delay)]);

            if ($advanced === 0) {
                return false;
            }

            $task->forceFill(['dispatch' => $next])->syncOriginalAttribute('dispatch');

            try {
                self::dispatch($task, $next)->delay($delay);
            } catch (Throwable $e) {
                // The pending generation remains in the database for tasks:redispatch.
                report($e);
            }

            return false;
        }
    }

    /**
     * Whether this job should run: the first run of a queued task, or an
     * unclaimed latest continuation of a staged task that is still running.
     */
    private function isCurrent(Task $task): bool
    {
        return $this->dispatch === 0
            ? $task->status === TaskStatus::Queued
            : $task->status === TaskStatus::Running && $task->dispatch === $this->dispatch && $task->claimed_dispatch < $this->dispatch;
    }

    /**
     * The job failed outside handle() (it timed out, the worker lost it, the
     * queue's database was locked…): end the task, or the server stays blocked.
     * A job that a later run of its task replaced leaves the task alone.
     */
    public function failed(?Throwable $e): void
    {
        $task = $this->task->fresh();

        if ($task === null || ! in_array($task->status, [TaskStatus::Queued, TaskStatus::Running], true)) {
            return;
        }

        if ($this->dispatch !== $task->dispatch) {
            return;
        }

        app(TaskFailer::class)->fail($task, 'The queue job of this task failed ('.($e === null ? 'unknown error' : class_basename($e)).'). See the failed jobs (php artisan queue:failed).', $e);
    }

    /**
     * Proxmox messages are useful to admins; anything else is a bug we log.
     */
    private function messageFor(Throwable $e): string
    {
        // Task errors are stored in English, with their placeholders filled in.
        if ($e instanceof ProvisioningException) {
            return __($e->getMessage(), $e->replacements(), 'en');
        }

        if ($e instanceof ProxmoxException || $e instanceof TaskDeadlineExceeded || $e instanceof ForeignVm) {
            return $e->getMessage();
        }

        report($e);

        return 'Unexpected error ('.class_basename($e).'). See the application log.';
    }
}
