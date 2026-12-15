<?php

declare(strict_types=1);

namespace App\Provisioning\Stages;

use App\Models\Task;

/** A remote operation must settle before the panel can safely finish the task. */
interface WaitsForRemoteCompletion
{
    public function waitsForRemoteCompletion(Task $task): bool;
}
