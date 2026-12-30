<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

use App\Enums\CapacityResource;
use App\Enums\IpVersion;
use App\Enums\NodeStatus;
use App\Models\IpPool;
use App\Models\Node;
use App\Models\Storage;
use App\Provisioning\Placement\NodePlacer;
use App\Support\Time\PanelTime;
use Illuminate\Support\Facades\DB;

/**
 * Writes today's capacity sample of every node, storage and IPv4 pool
 * (docs/adr/0094). A later run of the same day replaces it, so the last
 * figures of a day count. Nodes that are not online and storages nobody can
 * read now leave a gap instead of a wrong value.
 */
final class CapacityHistory
{
    public function __construct(private readonly NodePlacer $placer) {}

    /** @return int samples written */
    public function record(): int
    {
        $day = PanelTime::local(now())->toDateString();
        $rows = [];
        $add = function (CapacityResource $resource, int $subject, float $used, float $capacity) use (&$rows, $day): void {
            if ($capacity > 0) {
                $rows[] = ['day' => $day, 'resource' => $resource->value, 'subject_id' => $subject, 'used' => max(0.0, $used), 'capacity' => $capacity, 'created_at' => now(), 'updated_at' => now()];
            }
        };

        $nodes = Node::query()->where('status', NodeStatus::Online)
            ->whereHas('cluster', fn ($query) => $query->where('is_active', true))
            ->with('storages')->get();
        $free = $this->placer->preloadNodeCapacities($nodes);
        $freeDisk = $this->placer->preloadStorageFreeMib($nodes);
        /** @var array<string, array{id: int, booked: float, capacity: float, used: float|null, size: float}> $storages */
        $storages = [];
        $shared = self::sharedStorages();

        foreach ($nodes as $node) {
            if ($node->cpu_cores !== null) {
                $capacity = $node->cpu_cores * (float) $node->cpu_overcommit;
                $add(CapacityResource::Cpu, $node->id, $capacity - (float) $free[$node->id]['cpu_cores'], $capacity);
            }

            if ($node->memory_bytes !== null) {
                $capacity = intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit;
                $add(CapacityResource::Memory, $node->id, $capacity - (float) $free[$node->id]['memory_mib'], $capacity);
            }

            foreach ($node->storages as $storage) {
                if (! $storage->is_available || ($storage->total_bytes ?? 0) <= 0 || ! ($storage->supportsVmDisks() || $storage->use_for_backups)) {
                    continue;
                }

                $key = self::storageKey($storage, $node->cluster_id);
                $size = (float) intdiv((int) $storage->total_bytes, 1024 ** 2);
                $capacity = $size * (float) $node->disk_overcommit;
                $known = $storages[$key] ?? null;
                $storages[$key] = [
                    'id' => $shared[$storage->id] ?? $storage->id,
                    'booked' => $storage->supportsVmDisks() ? $capacity - ($freeDisk[$storage->id] ?? 0.0) : 0.0,
                    // Nodes of one cluster may have different over-commit: the lowest counts, as in the reports.
                    'capacity' => $storage->supportsVmDisks() ? min($known['capacity'] ?? PHP_FLOAT_MAX, $capacity) : 0.0,
                    'used' => $storage->used_bytes === null ? ($known['used'] ?? null) : (float) intdiv($storage->used_bytes, 1024 ** 2),
                    'size' => $size,
                ];
            }
        }

        foreach ($storages as $storage) {
            $add(CapacityResource::DiskBooked, $storage['id'], $storage['booked'], $storage['capacity']);

            if ($storage['used'] !== null) {
                $add(CapacityResource::DiskUsed, $storage['id'], $storage['used'], $storage['size']);
            }
        }

        $pools = IpPool::query()->where('is_active', true)->where('version', IpVersion::V4)->withCount([
            'addresses',
            'addresses as free_count' => fn ($query) => $query->whereNull('server_id')->whereNull('server_move_id')->where('is_reserved', false),
        ])->get();

        foreach ($pools as $pool) {
            $size = (int) $pool->getAttribute('addresses_count');
            $add(CapacityResource::Addresses, $pool->id, $size - (int) $pool->getAttribute('free_count'), $size);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('capacity_samples')->upsert($chunk, ['resource', 'subject_id', 'day'], ['used', 'capacity', 'updated_at']);
        }

        CapacityForecasts::forget();

        return count($rows);
    }

    /**
     * One row stands for a storage nodes share, whichever of them are online.
     * Versions before 1.1.0 kept its samples under changing rows, so readers
     * need this too.
     *
     * @return array<int, int> the row that stands for it by the id of each of its rows
     */
    public static function sharedStorages(): array
    {
        $standing = [];
        $ids = [];
        foreach (Storage::query()->where('is_shared', true)->whereHas('node')->with('node:id,cluster_id')->orderBy('id')->get(['id', 'node_id', 'name', 'is_shared']) as $storage) {
            $ids[$storage->id] = $standing[self::storageKey($storage, $storage->node->cluster_id)] ??= $storage->id;
        }

        return $ids;
    }

    private static function storageKey(Storage $storage, int $clusterId): string
    {
        return $storage->is_shared ? "shared:{$clusterId}:{$storage->name}" : "storage:{$storage->id}";
    }
}
