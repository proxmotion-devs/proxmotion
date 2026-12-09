<?php

declare(strict_types=1);

namespace App\Provisioning\Stages;

use App\Models\Task;

/**
 * A staged pipeline that has something to put back when its task runs past
 * the deadline (StageRunner calls it, then throws TaskDeadlineExceeded, when
 * a stage that ran past the deadline still has to wait).
 */
interface HandlesDeadline
{
    public function deadlineExceeded(Task $task, string $stage): void;
}
