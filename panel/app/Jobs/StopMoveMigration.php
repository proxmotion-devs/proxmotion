<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ServerMoveStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Provisioning\Pipelines\MoveServerPipeline;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Stops the copy of a move off the HTTP request and the failed task, and
 * waits for Proxmox to clean it up (docs/adr/0037 §7): the stop and the
 * source VM's start again may take minutes. Queued when an administrator
 * marks a move failed whose copy may still run (they mark it failed again
 * once the copy is over), and when a move's task failed while its copy may
 * still run (TaskFailer): the move then holds its target VMID and addresses
 * until this job knows whether Proxmox copied the VM, and runs again while
 * Proxmox cannot be reached.
 */
class StopMoveMigration implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Longer than the stop (300 s) and the start again (120 s) together. */
    public int $timeout = 600;

    public int $uniqueFor = 600;

    /** Seconds between two tries while whether the VM moved is not known; after an hour, ten minutes. */
    public const int RETRY_SECONDS = 60;

    public const int SLOW_RETRY_SECONDS = 600;

    private const int FAST_ATTEMPTS = 60;

    public function __construct(public int $taskId, public int $attempt = 1) {}

    public function uniqueId(): string
    {
        return (string) $this->taskId;
    }

    public function failed(?Throwable $error): void
    {
        if (! $this->job instanceof SyncJob && config('queue.default') !== 'sync') {
            self::dispatch($this->taskId, $this->attempt + 1)->delay(self::SLOW_RETRY_SECONDS);
        }
    }

    public function handle(MoveServerPipeline $moves): void
    {
        Cache::lock('settle-move:'.$this->taskId, 660)->get(fn () => $this->settle($moves));
    }

    private function settle(MoveServerPipeline $moves): void
    {
        $task = Task::query()->find($this->taskId);

        // Delayed deliveries can outlive settlement and even a later finish task.
        $move = $task?->move;
        if ($task === null || $move === null || $task->stage !== 'migrate') {
            return;
        }
        if ($task->status !== TaskStatus::Running
            && ! ($task->status === TaskStatus::Failed && $move->status === ServerMoveStatus::Failed && $move->settling_at !== null)) {
            return;
        }

        $moves->deadlineExceeded($task, 'migrate');

        $move = $task->move?->fresh();

        // Settled, or the task still runs (an administrator's *Mark as failed*: they try again).
        if ($move === null || $move->status !== ServerMoveStatus::Failed || $move->settling_at === null) {
            return;
        }

        // Not known yet (Proxmox unreachable, the copy still stopping): look again later. The
        // target VMID and addresses stay held meanwhile, never given to another server.
        if ($this->job === null || $this->job instanceof SyncJob) {
            return;
        }

        if ($this->attempt === self::FAST_ATTEMPTS) {
            report(new RuntimeException("Whether Proxmox copied the VM of move {$move->uuid} is still not known after an hour."));
        }

        self::dispatch($this->taskId, $this->attempt + 1)
            ->delay($this->attempt < self::FAST_ATTEMPTS ? self::RETRY_SECONDS : self::SLOW_RETRY_SECONDS);
    }
}
