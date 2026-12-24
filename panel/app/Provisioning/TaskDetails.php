<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\Backup;
use App\Models\IpAddress;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Snapshot;
use App\Models\Task;
use App\Models\User;

/**
 * What the task history keeps of a task's time (docs/adr/0092): who asked for
 * it, where the server was, and what changed, by name, so it stays readable
 * after nodes, storages, templates or administrators are renamed or deleted.
 * Built from named columns only, never from the task's inputs as a whole, so
 * no password, key or script input can end up in it.
 *
 * @phpstan-type Values array<string, scalar|list<string>|null>
 * @phpstan-type Details array{actor: string|null, actor_type: string, place: Values, facts: Values, before?: Values, changes: list<array{field: string, from: scalar|list<string>|null, to: scalar|list<string>|null}>}
 */
final class TaskDetails
{
    /** Where the server is; shown for every task. */
    private const array PLACE = ['hostname', 'location', 'cluster', 'node', 'storage', 'vmid'];

    private const int MAX_ADDRESSES = 64;

    /**
     * Everything of a server the history compares. Callers that write the
     * server before they start its task pass what this returned before.
     *
     * @return Values
     */
    public static function snapshot(Server $server): array
    {
        $server = Server::query()->with(['location', 'cluster', 'node', 'storage', 'osTemplate', 'package'])->findOrFail($server->id);

        return [
            'hostname' => $server->hostname,
            'location' => $server->location->name,
            'cluster' => $server->cluster->name,
            'node' => $server->node->name,
            'storage' => $server->storage?->name,
            'vmid' => $server->vmid,
            'os_template' => $server->lxc_archive === null ? $server->osTemplate?->name : basename($server->lxc_archive),
            'package' => $server->package?->name,
            'cpu_cores' => $server->cpu_cores,
            'memory_mib' => $server->memory_mib,
            'disk_mib' => $server->disk_mib,
            'port_speed_mbps' => $server->port_speed_mbps,
            'throttled_mbps' => $server->throttled_mbps,
            'traffic_bytes' => $server->traffic_bytes,
            ...ResourceLimits::of($server)->columns(),
            ...BackupSlots::of($server)->columns(),
            'addresses' => array_values($server->ipAddresses()->reorder()->orderByDesc('is_primary')->orderBy('id')->limit(self::MAX_ADDRESSES)->get()
                ->map(fn (IpAddress $address): string => $address->address)->all()),
        ];
    }

    /**
     * @param  Values  $before
     * @param  array<string, mixed>|null  $input
     * @return Details
     */
    public static function begin(Server $server, TaskType $type, User|ApiToken|null $actor, array $before, ?array $input): array
    {
        return [
            'actor' => $actor?->name,
            'actor_type' => match (true) {
                $actor instanceof User => 'user',
                $actor instanceof ApiToken => 'api',
                default => 'panel',
            },
            'place' => array_intersect_key($before, array_flip(self::PLACE)),
            'facts' => self::factsAtStart($server, $type, $before, $input ?? []),
            'before' => $before,
            'changes' => [],
        ];
    }

    /**
     * Compare the server with what it was once the task has ended, however it
     * ended: a failed change of resources may have written some of them.
     */
    public static function finish(Task $task): void
    {
        $details = $task->details;
        $server = Server::query()->find($task->server_id);

        if (! isset($details['before']) || $server === null) {
            return;
        }

        $now = self::snapshot($server);
        $changes = [];

        foreach ($details['before'] as $field => $value) {
            $new = $now[$field] ?? null;

            // JSON gives whole floats back as integers.
            if ($value !== $new && ! (is_numeric($value) && is_numeric($new) && (float) $value === (float) $new)) {
                $changes[] = ['field' => $field, 'from' => $value, 'to' => $new];
            }
        }

        unset($details['before']);
        $details['changes'] = $changes;
        $details['facts'] = [...$details['facts'], ...self::factsAtEnd($task)];
        $task->forceFill(['details' => $details])->save();
    }

    /**
     * @param  Values  $before
     * @param  array<string, mixed>  $input
     * @return Values
     */
    private static function factsAtStart(Server $server, TaskType $type, array $before, array $input): array
    {
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) ? $input[$key] : null;

        return array_filter(match ($type) {
            TaskType::Create, TaskType::Adopt => array_intersect_key($before, array_flip(['os_template', 'package', 'cpu_cores', 'memory_mib', 'disk_mib', 'addresses'])),
            // Under the server's lock the new system is already recorded.
            TaskType::Reinstall => ['os_template' => self::snapshot($server)['os_template']],
            TaskType::MoveDisk => ['target_storage' => $text('storage'), 'size_mib' => is_int($input['required_mib'] ?? null) ? $input['required_mib'] : null],
            TaskType::CreateBackup => ['backup_kind' => $text('kind'), 'backup_label' => $text('label'), 'backup_storage' => $text('storage')],
            TaskType::RestoreBackup, TaskType::DeleteBackup => self::backup($text('backup')),
            TaskType::CreateSnapshot => ['snapshot_label' => $text('label')],
            TaskType::RollbackSnapshot, TaskType::DeleteSnapshot => ['snapshot_label' => Snapshot::query()->where('uuid', $text('snapshot'))->value('label')],
            default => [],
        }, fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @return Values
     */
    private static function factsAtEnd(Task $task): array
    {
        $move = $task->server_move_id === null ? null : ServerMove::query()
            ->with(['targetLocation', 'targetCluster', 'targetNode', 'targetStorage'])->find($task->server_move_id);

        if ($move !== null) {
            return array_filter([
                'move_kind' => $move->kind->value,
                // Null until the move read the VM's power state.
                'move_live' => $move->was_running === null ? null : $move->was_running && $move->target_location_id === $move->source_location_id,
                'target' => implode(' · ', array_filter([$move->targetLocation->name, $move->targetCluster->name, $move->targetNode->name, $move->targetStorage?->name, 'VM '.$move->target_vmid])),
            ], fn (mixed $value): bool => $value !== null);
        }

        return $task->type === TaskType::CreateBackup && is_string($task->input['backup'] ?? null)
            ? array_filter(self::backup($task->input['backup']), fn (mixed $value): bool => $value !== null)
            : [];
    }

    /**
     * @return Values
     */
    private static function backup(?string $uuid): array
    {
        $backup = $uuid === null ? null : Backup::query()->where('uuid', $uuid)->first();

        return $backup === null ? [] : [
            'backup_kind' => $backup->kind->value,
            'backup_label' => $backup->label,
            'backup_storage' => $backup->storage,
            'backup_bytes' => $backup->size_bytes,
            'backup_taken_at' => $backup->created_at?->toIso8601String(),
        ];
    }
}
