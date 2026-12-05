<?php

declare(strict_types=1);

namespace App\Provisioning\Stages;

use App\Models\Task;

/**
 * A staged pipeline that has something to put back when its task runs past
 * the deadline (StageRunner throws TaskDeadlineExceeded before the stage
 * runs again, so the stage itself never sees it).
 */
interface HandlesDeadline
{
    public function deadlineExceeded(Task $task, string $stage): void;
}
