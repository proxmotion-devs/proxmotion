<?php

declare(strict_types=1);

namespace App\Provisioning\Stages;

use App\Domain\Settings\PanelSettings;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Runs the stages of a staged task (docs/adr/0032) until one has to wait or
 * all are done. The stage a task is in is kept on the task, so the next run,
 * queued by RunServerTask after the wait, continues there.
 */
final readonly class StageRunner
{
    /** Seconds of work after which a run stops and queues the rest, far below a job's timeout. */
    public const RUN_BUDGET_SECONDS = 300;

    /** Seconds until a stage that could not reach Proxmox is run again. */
    public const UNREACHABLE_RETRY_SECONDS = 15;

    /** The same when Proxmox took the request and did not answer: every try keeps one of its few API processes busy. */
    public const TIMED_OUT_RETRY_SECONDS = 60;

    /** How often a stage whose Proxmox task timed out on its storage's lock runs again. */
    public const STORAGE_LOCK_RETRIES = 5;

    /**
     * A run that could not reach Proxmox (a node restarting, a network
     * outage of a few seconds): the stage is run again after a short wait,
     * since a Proxmox task it started goes on meanwhile and failing the task
     * would leave the panel's state behind Proxmox's. Only while the task has
     * time left: past its deadline it ends like any stage that has to wait.
     *
     * Not when a request that may have reached Proxmox was lost before its
     * task was known (no UPID in the stage): sending it again could start a
     * second clone, migration or disk move.
     *
     * @return int the seconds until the task should run again
     *
     * @throws ProxmoxUnreachable when trying again is not safe
     * @throws TaskDeadlineExceeded when the task is past its deadline
     */
    public function retryAfterUnreachable(Task $task, StagedPipeline $pipeline, ProxmoxUnreachable $e): int
    {
        if ($e->maybeSent && ! is_string($task->stageValue('upid'))) {
            throw $e;
        }

        $minutes = $this->deadlineMinutes($pipeline);
        $deadline = $task->deadline_at ?? Carbon::now()->addMinutes($minutes);
        $task->forceFill(['deadline_at' => $deadline, 'heartbeat_at' => Carbon::now()])->save();

        if (Carbon::now()->greaterThanOrEqualTo($deadline) && ! $this->waitsForRemoteCompletion($task, $pipeline)) {
            if ($pipeline instanceof HandlesDeadline) {
                $pipeline->deadlineExceeded($task, $task->stage ?? $pipeline->stages()[0]);
            }

            throw TaskDeadlineExceeded::after($minutes);
        }

        Log::warning('A staged task could not reach Proxmox; its stage runs again.', ['task' => $task->uuid, 'stage' => $task->stage, 'error' => $e->getMessage()]);

        return $e->timedOut ? self::TIMED_OUT_RETRY_SECONDS : self::UNREACHABLE_RETRY_SECONDS;
    }

    private function waitsForRemoteCompletion(Task $task, StagedPipeline $pipeline): bool
    {
        return $pipeline instanceof WaitsForRemoteCompletion && $pipeline->waitsForRemoteCompletion($task);
    }

    private function deadlineMinutes(StagedPipeline $pipeline): int
    {
        return max(1, $pipeline instanceof HasOwnDeadline ? $pipeline->deadlineMinutes() : (int) PanelSettings::get('provisioning_deadline_minutes'));
    }

    /**
     * @return int|null null once the last stage is done, else the seconds until the task should run again
     *
     * @throws TaskDeadlineExceeded when the task is past its deadline
     * @throws ProxmoxUnreachable when a stage cannot reach Proxmox (retryAfterUnreachable())
     * @throws ProxmoxRequestFailed when Proxmox refuses a request, or does not pass one on to the node
     */
    public function advance(Task $task, StagedPipeline $pipeline): ?int
    {
        $stages = $pipeline->stages();
        $started = Carbon::now();
        $minutes = $this->deadlineMinutes($pipeline);
        $stage = $task->stage ?? $stages[0];
        $index = array_search($stage, $stages, true);

        if ($index === false) {
            throw new RuntimeException("Unknown stage {$stage}.");
        }

        $deadline = $task->deadline_at ?? $started->copy()->addMinutes($minutes);

        // Only while it still runs: one cancelled between its claim and its first
        // stage must not replace a backup any more.
        if (Task::query()->whereKey($task->id)->where('status', TaskStatus::Running)->doesntExist()) {
            return null;
        }

        $task->forceFill(['stage' => $stage, 'deadline_at' => $deadline])->save();

        while (true) {
            // Past the deadline a stage still gets its run, so work that
            // finished in the meantime (a migration that ended between two
            // checks) is recorded; only a stage that would have to wait again
            // ends the task.
            $delay = $pipeline->runStage($task, $stage);
            $task->forceFill(['heartbeat_at' => Carbon::now()])->save();

            if ($delay !== null) {
                if (Carbon::now()->greaterThanOrEqualTo($task->deadline_at ?? $deadline) && ! $this->waitsForRemoteCompletion($task, $pipeline)) {
                    if ($pipeline instanceof HandlesDeadline) {
                        $pipeline->deadlineExceeded($task, $stage);
                    }

                    throw TaskDeadlineExceeded::after($minutes);
                }

                return max(0, $delay);
            }

            $next = $stages[++$index] ?? null;

            // Only while it still runs: an administrator or a billing system may
            // have cancelled it during the stage (TaskFailer), and a cancelled
            // backup must not go on into recording or pruning. RunServerTask
            // then finds it ended and leaves it as it is.
            $advanced = Task::query()->whereKey($task->id)->where('status', TaskStatus::Running)
                ->update(['stage' => $next, 'stage_state' => null]);

            if ($advanced === 0) {
                return null;
            }

            $task->forceFill(['stage' => $next, 'stage_state' => null])->syncOriginalAttributes(['stage', 'stage_state']);

            if ($next === null) {
                return null;
            }

            $stage = $next;

            if ($started->diffInSeconds(Carbon::now()) >= self::RUN_BUDGET_SECONDS) {
                return 0;
            }
        }
    }

    /**
     * A Proxmox task of the current stage: started once, then checked once
     * per run until it has finished.
     *
     * @param  Closure(): ?Upid  $start  starts the Proxmox task; null when there is nothing to wait for
     * @return int|null null once it has finished (or nothing was started), else the seconds until the next check
     *
     * @throws ProxmoxTaskFailed when it fails or does not finish within $timeoutSeconds
     * @throws ProxmoxUnreachable when the operation cannot reach Proxmox
     */
    /**
     * Wait, without sleeping, until $reached() says so: null once it does,
     * else the seconds until the next check; $timeoutMessage fails the stage
     * after $timeoutSeconds. For a VM Proxmox HA manages, a start, stop or
     * shutdown task ends once the HA manager has the request, and the VM
     * follows a few seconds later (PVE 9.3.1, 2026-12-07).
     *
     * @param  Closure(): bool  $reached
     *
     * @throws ProvisioningException
     */
    public function until(Task $task, Closure $reached, int $timeoutSeconds, string $timeoutMessage, int $pollSeconds = 2): ?int
    {
        if ($reached()) {
            $task->rememberForStage(['until_deadline' => null]);

            return null;
        }

        $deadline = $task->stageValue('until_deadline');

        if (! is_int($deadline)) {
            $task->rememberForStage(['until_deadline' => Carbon::now()->addSeconds($timeoutSeconds)->getTimestamp()]);
        } elseif (Carbon::now()->getTimestamp() >= $deadline) {
            throw new ProvisioningException($timeoutMessage, ['seconds' => (string) $timeoutSeconds]);
        }

        return $pollSeconds;
    }

    public function proxmoxTask(Task $task, ProxmoxClient $client, Closure $start, ?int $timeoutSeconds, int $pollSeconds = 2): ?int
    {
        $value = $task->stageValue('upid');

        if (! is_string($value)) {
            try {
                $upid = $start();
            } catch (ProxmoxRequestFailed $e) {
                if (! self::workerNotStarted($e)) {
                    throw $e;
                }

                return $this->retryAfterStorageLock($task, $e);
            }

            if ($upid === null) {
                return null;
            }

            $task->rememberForStage(['upid' => $upid->value, 'upid_deadline' => $timeoutSeconds === null ? null : Carbon::now()->addSeconds($timeoutSeconds)->getTimestamp()]);
        } else {
            $upid = Upid::parse($value);
        }

        // A finished task's UPID stays until the stage ends (run() clears the
        // stage's state as it moves on): a backup cancelled in between still
        // finds the vzdump that wrote its archive (TaskFailer::stopBackup()).
        // A stage run again checks the finished task instead of starting one.
        try {
            if ($client->taskWaiter()->check($upid)) {
                return null;
            }
        } catch (ProxmoxTaskFailed $e) {
            return $this->retryAfterStorageLock($task, $e);
        }

        $deadline = $task->stageValue('upid_deadline');

        if ($timeoutSeconds !== null && is_int($deadline) && Carbon::now()->getTimestamp() >= $deadline) {
            throw ProxmoxTaskFailed::timedOut($upid, $timeoutSeconds);
        }

        return $pollSeconds;
    }

    /**
     * Many tasks on one storage at once wait for its lock, and Proxmox fails those that
     * wait longer than its timeout before they change anything ("can't lock file
     * '/var/lock/pve-manager/pve-storage-local-lvm' - got timeout": clones and resizes of
     * 100 servers ordered within a minute, PVE 9.3.1, 2026-12-16). The stage runs again,
     * later each time, a few times; it checks what exists before it starts the task again.
     */
    private function retryAfterStorageLock(Task $task, ProxmoxTaskFailed|ProxmoxRequestFailed $failure): int
    {
        $retries = $task->stageValue('lock_retries');
        $retries = is_int($retries) ? $retries : 0;
        $transient = $failure instanceof ProxmoxRequestFailed
            || preg_match("/can't lock file '[^']*\/pve-storage-[^']*' - got timeout/", $failure->getMessage()) === 1;

        if ($retries >= self::STORAGE_LOCK_RETRIES || ! $transient) {
            throw $failure;
        }

        $task->rememberForStage(['upid' => null, 'upid_deadline' => null, 'lock_retries' => $retries + 1]);

        return 15 * ($retries + 1);
    }

    /**
     * Proxmox answers "got no worker upid - start worker failed" when the worker it forked
     * died before it began its task (seen once among 130 clones at once, PVE 9.3.1): no
     * task ran, so the request can be sent again.
     */
    public static function workerNotStarted(ProxmoxRequestFailed $failure): bool
    {
        return str_contains($failure->getMessage(), 'got no worker upid - start worker failed');
    }
}
