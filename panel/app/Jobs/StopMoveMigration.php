<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Task;
use App\Provisioning\Pipelines\MoveServerPipeline;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Stops the copy of a move an administrator marks as failed and waits for
 * Proxmox to clean it up (docs/adr/0037 §7), off the HTTP request: the stop
 * and the source VM's start again may take minutes. The administrator marks
 * the task failed again once the copy is over.
 */
class StopMoveMigration implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Longer than the stop (300 s) and the start again (120 s) together. */
    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function __construct(public int $taskId) {}

    public function uniqueId(): string
    {
        return (string) $this->taskId;
    }

    public function handle(MoveServerPipeline $moves): void
    {
        $task = Task::query()->find($this->taskId);

        if ($task !== null) {
            $moves->deadlineExceeded($task, 'migrate');
        }
    }
}
