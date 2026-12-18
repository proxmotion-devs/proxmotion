<?php

declare(strict_types=1);

namespace App\Domain\Usage;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use Illuminate\Support\Facades\DB;

/**
 * A billing system or administrator suspends a server the panel suspended over its
 * traffic quota or a usage limit: the suspension becomes theirs, so the panel never
 * unsuspends it by itself (docs/adr/0039 §8).
 */
final class SuspensionTakeover
{
    /**
     * Takes the panel's suspension over under the server's lock. False when the
     * server is not suspended by the panel (any more).
     *
     * @throws TaskAlreadyRunning while a task (the panel's own unsuspend) is queued
     *                            or running: it would make the server active again
     */
    public function takeOver(Server $server, ?string $reason): bool
    {
        return DB::transaction(function () use ($server, $reason): bool {
            $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            if ($current->status !== ServerStatus::Suspended || $current->suspension_cause === null) {
                return false;
            }

            if ($current->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->lockForUpdate()->exists()) {
                throw new TaskAlreadyRunning;
            }

            $current->forceFill(['suspension_cause' => null, 'suspension_reason' => $reason ?? $current->suspension_reason])->save();
            $server->setRawAttributes($current->getAttributes(), true);

            return true;
        });
    }
}
