<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Server;
use App\Models\Task;

/**
 * Addresses a failed address or resource task was to release: it failed
 * before they were out of the VM's firewall, so they are still assigned to
 * the server. The next such task releases them, or the server would hold
 * them for good.
 */
final class PendingReleases
{
    private const array TYPES = [TaskType::ChangeAddresses, TaskType::ChangePrimaryAddress, TaskType::ChangeResources];

    /**
     * @return list<int>
     */
    public static function of(Server $server): array
    {
        $lastSucceededId = Task::query()
            ->where('server_id', $server->id)
            ->whereIn('type', self::TYPES)
            ->where('status', TaskStatus::Succeeded)
            ->max('id');

        $ids = Task::query()
            ->where('server_id', $server->id)
            ->whereIn('type', self::TYPES)
            ->where('status', TaskStatus::Failed)
            ->when(is_numeric($lastSucceededId), fn ($query) => $query->where('id', '>', (int) $lastSucceededId))
            ->latest('id')
            ->limit(100)
            ->get(['id', 'input'])
            ->flatMap(fn (Task $task) => array_map('intval', (array) ($task->input['release_address_ids'] ?? [])))
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        // Only those still the server's, and never its primary (a later change may have made one primary again).
        return array_values(array_map('intval', $server->ipAddresses()
            ->whereIn('id', $ids)
            ->where('is_primary', false)
            ->pluck('id')
            ->all()));
    }
}
