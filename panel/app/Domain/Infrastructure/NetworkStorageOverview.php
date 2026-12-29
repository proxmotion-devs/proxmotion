<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Extensions\DeviceStorages;
use App\Enums\NodeStatus;
use App\Enums\StorageHealth;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use stdClass;

/** Work out aliases and the newest reading before filtering or paginating (ADR 0104). */
final class NetworkStorageOverview
{
    private const int PER_PAGE = 25;

    /**
     * @param  array{state: string, type: string|null, cluster: string|null, search: string|null}  $filters
     * @return array<string, mixed>
     */
    public function page(array $filters, bool $links, bool $withDevices = false): array
    {
        $clusters = Cluster::query()->inScope()->orderBy('name')->get(['id', 'uuid', 'name', 'last_synced_at'])->keyBy('id');
        $shares = NetworkStorage::query()->inScope()->whereIn('cluster_id', $clusters->keys())
            ->orderBy('cluster_id')->orderBy('name')->get();
        $nodes = Node::query()->inScope()->whereIn('cluster_id', $shares->pluck('cluster_id')->unique())
            ->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id', 'status']);
        $readings = Storage::query()->inScope()->whereIn('node_id', $nodes->modelKeys())
            ->whereIn('name', $shares->pluck('name')->unique())
            ->get(['id', 'node_id', 'name', 'type', 'content', 'is_available', 'unavailable_since', 'total_bytes', 'used_bytes', 'updated_at', 'health', 'health_problems']);
        /** @var array<int, array<string, Storage>> $byNode */
        $byNode = [];
        foreach ($readings as $reading) {
            $byNode[$reading->node_id][$reading->name] = $reading;
        }

        $byCluster = $nodes->groupBy('cluster_id');
        $capacity = $aliases = $rows = [];
        $counts = ['all' => $shares->count(), 'attention' => 0, 'disabled' => 0, 'missing' => 0];
        $unreachable = 0;

        foreach ($shares as $share) {
            $cluster = $clusters->get($share->cluster_id);
            if ($cluster === null) {
                continue;
            }
            $key = $share->shareKey();
            if ($share->is_present) {
                $aliases[$key][$share->id] = "{$cluster->name} / {$share->name}";
            }

            $states = $ids = $problems = [];
            $health = StorageHealth::Unknown;
            $lost = false;
            $content = $share->content;
            foreach ($byCluster->get($cluster->id) ?? [] as $node) {
                $storage = $byNode[$node->id][$share->name] ?? null;
                if ($storage !== null && ! in_array($storage->type, [$share->type, 'unknown'], true)) {
                    $storage = null;
                }
                $state = self::state($share, $node, $storage);
                $states[] = [
                    'uuid' => $node->uuid, 'name' => $node->name, 'state' => $state,
                    'since' => $state === 'unreachable' ? $storage?->unavailable_since?->toIso8601String() : null,
                ];

                if ($storage === null) {
                    continue;
                }
                $ids[] = $storage->id;
                $content = $content ?: $storage->content;
                if ($state !== 'reachable' && $state !== 'unreachable') {
                    continue;
                }

                $lost = $lost || $state === 'unreachable';
                if ($health === StorageHealth::Unknown || $storage->health->isWorseThan($health)) {
                    $health = $storage->health;
                    $problems = $storage->health_problems ?? [];
                }

                if ($state === 'reachable' && $storage->total_bytes !== null && $storage->used_bytes !== null) {
                    // One resources response per cluster. Break ties deterministically within it.
                    $time = [$cluster->last_synced_at?->getTimestamp() ?? 0, $storage->updated_at?->getTimestamp() ?? 0, $storage->id];
                    if (! isset($capacity[$key]) || $time > $capacity[$key]['time']) {
                        $capacity[$key] = ['time' => $time, 'total' => $storage->total_bytes, 'used' => $storage->used_bytes];
                    }
                }
            }

            $unreachable += (int) $lost;
            $flags = [
                'all' => true,
                'attention' => ! $share->is_present || $health->rank() > 0,
                'missing' => ! $share->is_present,
                'disabled' => $share->is_present && $share->disabled,
            ];
            foreach (['attention', 'missing', 'disabled'] as $flag) {
                $counts[$flag] += (int) $flags[$flag];
            }

            if (! $flags[$filters['state']]
                || ($filters['type'] !== null && $share->type !== $filters['type'])
                || ($filters['cluster'] !== null && $cluster->uuid !== $filters['cluster'])
                || ($filters['search'] !== null && mb_stripos(implode("\n", [$share->name, $share->server, $share->target]), $filters['search']) === false)) {
                continue;
            }

            $rows[] = [
                'share' => $share, 'ids' => $ids, 'cluster' => $cluster->only(['uuid', 'name']),
                'nodes' => $states, 'content' => $content, 'health' => $health, 'health_problems' => $problems,
            ];
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $items = collect($rows)->sortByDesc(fn (array $row): int => $row['health']->rank())
            ->forPage($page, self::PER_PAGE)->values();
        [$servers, $backups] = self::usage(
            $items->pluck('ids')->flatten()->all(),
            $items->pluck('share.cluster_id')->all(),
            $items->pluck('share.name')->all(),
            $nodes->modelKeys(),
        );

        $devices = $withDevices ? DeviceStorages::devices($items->pluck('share')) : [];

        $data = [];
        foreach ($items as $row) {
            $share = $row['share'];
            $key = $share->shareKey();
            $other = $share->is_present ? ($aliases[$key] ?? []) : [];
            unset($other[$share->id]);
            $space = $share->is_present ? ($capacity[$key] ?? null) : null;
            $onStorage = $servers->only($row['ids']);
            $count = (int) $onStorage->sum('amount');
            $backup = $backups->get("{$share->cluster_id}:{$share->name}");
            unset($row['share'], $row['ids']);

            $data[] = [
                ...$row,
                ...$share->only(['id', 'name', 'type', 'version', 'server', 'target', 'disabled', 'is_present']),
                'missing_since' => $share->missing_since?->toIso8601String(),
                'aliases' => array_values($other), 'devices' => $devices[$share->id] ?? [],
                'total_bytes' => $space['total'] ?? null, 'used_bytes' => $space['used'] ?? null,
                'servers' => $count, 'backups' => (int) ($backup->amount ?? 0),
                'server_uuid' => $links && $count === 1 ? $onStorage->first()?->uuid : null,
                'backup_server_uuid' => $links && $backup !== null && $backup->first_uuid === $backup->last_uuid ? $backup->first_uuid : null,
            ];
        }

        return [
            'storages' => (new LengthAwarePaginator($data, count($rows), self::PER_PAGE, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ]))->withQueryString(),
            'counts' => $counts,
            'summary' => [
                'unreachable' => $unreachable,
                'total_bytes' => array_sum(array_column($capacity, 'total')),
                'used_bytes' => array_sum(array_column($capacity, 'used')),
            ],
            'filters' => $filters,
            'clusters' => $clusters->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name])->values(),
        ];
    }

    private static function state(NetworkStorage $share, Node $node, ?Storage $storage): string
    {
        return match (true) {
            ! $share->allows($node) => 'restricted',
            ! $share->is_present => 'unknown',
            $share->disabled => 'disabled',
            $node->status === NodeStatus::Offline => 'offline',
            $node->status !== NodeStatus::Online, $storage === null => 'unknown',
            $storage->is_available => 'reachable',
            $storage->unavailable_since !== null => 'unreachable',
            default => 'unknown',
        };
    }

    /**
     * @param  array<int, int>  $storageIds
     * @param  array<int, int>  $clusterIds
     * @param  array<int, string>  $names
     * @param  array<int, int>  $nodeIds
     * @return array{Collection<int, stdClass>, Collection<string, stdClass>}
     */
    private static function usage(array $storageIds, array $clusterIds, array $names, array $nodeIds): array
    {
        $servers = Server::query()->inScope()->occupying()->whereIn('storage_id', $storageIds)
            ->selectRaw('storage_id, count(*) as amount, min(uuid) as uuid')->groupBy('storage_id')->toBase()->get()
            ->keyBy(fn (stdClass $server): int => (int) $server->storage_id);
        $backups = Backup::query()->inScope()->whereIn('backups.cluster_id', $clusterIds)
            ->whereIn('backups.storage', $names)
            ->where(fn ($query) => $query->whereNull('backups.node_id')->orWhereIn('backups.node_id', $nodeIds))
            ->join('servers', 'servers.id', '=', 'backups.server_id')
            ->selectRaw('backups.cluster_id, backups.storage, count(*) as amount, min(servers.uuid) as first_uuid, max(servers.uuid) as last_uuid')
            ->groupBy('backups.cluster_id', 'backups.storage')->toBase()->get()
            ->keyBy(fn (stdClass $backup): string => "{$backup->cluster_id}:{$backup->storage}");

        return [$servers, $backups];
    }
}
