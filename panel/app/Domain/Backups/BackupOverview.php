<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Enums\BackupSchedule;
use App\Enums\ServerStatus;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Support\Database\Like;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The page *Server backups*: where backups go, every backup the panel took
 * with what its storage says of it, and servers whose schedule fell behind
 * (docs/adr/0107).
 */
final class BackupOverview
{
    private const int PER_PAGE = 25;

    public const array STATES = ['all', 'failed', 'missing', 'unverified', 'terminated'];

    /** Days without a backup after which a schedule fell behind: its interval and a missed window. */
    private const array LATE_AFTER_DAYS = ['daily' => 2, 'weekly' => 9, 'monthly' => 40];

    /**
     * @param  array{state: string, cluster: string|null, storage: string|null, search: string|null}  $filters
     * @return array<string, mixed>
     */
    public function page(array $filters): array
    {
        $clusters = Cluster::query()->inScope()->orderBy('name')->get(['id', 'uuid', 'name']);
        $counts = [];
        foreach (self::STATES as $state) {
            $counts[$state] = self::inState(Backup::query()->inScope(), $state)->count();
        }

        return [
            'backups' => $this->backups($filters, $clusters->firstWhere('uuid', $filters['cluster'])?->id),
            'counts' => $counts,
            'storages' => $this->storages(),
            'late' => self::late(now())->with(['package:id,backup_schedule'])->withMax('backups', 'created_at')->orderBy('hostname')
                ->paginate(10, ['*'], 'late')->withQueryString()
                ->through(fn (Server $server): array => [
                    'uuid' => $server->uuid, 'hostname' => $server->hostname,
                    'schedule' => BackupSchedules::of($server)->value,
                    'last_at' => self::iso($server->getAttribute('backups_max_created_at')),
                ]),
            'filters' => $filters,
            'clusters' => $clusters->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name])->values(),
        ];
    }

    /**
     * @param  array{state: string, cluster: string|null, storage: string|null, search: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function backups(array $filters, ?int $cluster): LengthAwarePaginator
    {
        return self::inState(Backup::query()->inScope(), $filters['state'])
            ->when($filters['cluster'] !== null, fn (Builder $query) => $query->where('cluster_id', $cluster ?? 0))
            ->when($filters['storage'] !== null, fn (Builder $query) => $query->where('storage', $filters['storage']))
            ->when($filters['search'] !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw("hostname like ? escape '!'", [Like::contains((string) $filters['search'])])
                ->orWhereRaw("label like ? escape '!'", [Like::contains((string) $filters['search'])])))
            ->with(['server.node.storages', 'cluster:id,uuid,name', 'osTemplate:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString()
            ->through(self::row(...));
    }

    /** @return array<string, mixed> */
    private static function row(Backup $backup): array
    {
        return [
            'id' => $backup->uuid,
            'server' => ['uuid' => $backup->server->uuid, 'hostname' => $backup->server->hostname, 'terminated' => $backup->server->status === ServerStatus::Terminated],
            'cluster' => $backup->cluster->only(['uuid', 'name']),
            'storage' => $backup->storage,
            'kind' => $backup->kind->value,
            'label' => $backup->label,
            'os_template' => $backup->osTemplate?->name,
            'size_bytes' => $backup->size_bytes,
            'created_at' => $backup->created_at?->toIso8601String(),
            ...$backup->condition(),
            'unrestorable_reason' => $backup->server->status === ServerStatus::Terminated ? null
                : ServerBackups::notRestorable($backup, $backup->server, $backup->server->node->storages->keyBy('name'))?->translatedMessage(),
        ];
    }

    /**
     * @param  Builder<Backup>  $query
     * @return Builder<Backup>
     */
    private static function inState(Builder $query, string $state): Builder
    {
        return match ($state) {
            'failed' => $query->where('verified', false),
            'missing' => $query->whereNotNull('missing_since'),
            // Only a Proxmox Backup Server verifies backups.
            'unverified' => $query->whereNull('verified')->whereNull('missing_since')->whereExists(fn ($storages) => $storages->selectRaw('1')
                ->from('storages')->join('nodes', 'nodes.id', '=', 'storages.node_id')
                ->whereColumn('nodes.cluster_id', 'backups.cluster_id')->whereColumn('storages.name', 'backups.storage')->where('storages.type', 'pbs')),
            'terminated' => $query->whereHas('server', fn (Builder $servers) => $servers->where('status', ServerStatus::Terminated)),
            default => $query,
        };
    }

    /**
     * Active servers a schedule applies to whose newest backup is too old.
     * New ones have as long as a schedule takes.
     *
     * @return Builder<Server>
     */
    public static function late(CarbonInterface $now): Builder
    {
        return Server::query()->inScope()->where('status', ServerStatus::Active)->where('backup_slots', '>', 0)
            ->where(function (Builder $any) use ($now): void {
                foreach (self::LATE_AFTER_DAYS as $schedule => $days) {
                    $limit = $now->copy()->subDays($days);
                    $any->orWhere(fn (Builder $query) => $query
                        ->where(fn (Builder $applies) => $applies->where('servers.backup_schedule', $schedule)
                            ->orWhere(fn (Builder $inherits) => $inherits->whereNull('servers.backup_schedule')
                                ->whereHas('package', fn (Builder $package) => $package->where('backup_schedule', BackupSchedule::from($schedule)))))
                        ->where('servers.created_at', '<', $limit)
                        ->whereDoesntHave('backups', fn (Builder $backups) => $backups->where('created_at', '>=', $limit)->whereNull('missing_since')));
                }
            });
    }

    /**
     * The storages backups go to or lie on; a shared one once per cluster.
     *
     * @return list<array<string, mixed>>
     */
    private function storages(): array
    {
        $used = Backup::query()->inScope()->toBase()
            ->selectRaw('cluster_id, storage, node_id, count(*) as amount, sum(size_bytes) as bytes, min(checked_at) as checked_at')
            ->groupBy('cluster_id', 'storage', 'node_id')->get();
        $rows = [];

        foreach (Storage::query()->inScope()
            ->whereHas('node', fn ($query) => $query->withoutTrashed()->whereHas('cluster'))
            ->where(fn (Builder $query) => $query->where('use_for_backups', true)->orWhereIn('name', $used->pluck('storage')->unique()->all()))
            ->with('node.cluster:id,uuid,name')->orderBy('name')->orderBy('id')->get() as $storage) {
            /** @var Node $node */
            $node = $storage->node;
            $here = $used->filter(fn ($row): bool => (int) $row->cluster_id === $node->cluster_id && $row->storage === $storage->name
                && ($storage->is_shared || (int) $row->node_id === $node->id));
            if (! $storage->use_for_backups && $here->isEmpty()) {
                continue;
            }

            $key = $storage->is_shared ? "{$node->cluster_id}:{$storage->name}" : "{$node->cluster_id}:{$storage->name}:{$node->id}";
            // Of a shared storage the node that reaches it speaks.
            if (isset($rows[$key]) && ($rows[$key]['available'] || ! $storage->is_available)) {
                $rows[$key]['use_for_backups'] = $rows[$key]['use_for_backups'] || $storage->use_for_backups;

                continue;
            }

            $rows[$key] = [
                'name' => $storage->name,
                'type' => $storage->type,
                'cluster' => $node->cluster->only(['uuid', 'name']),
                'node' => $storage->is_shared ? null : $node->only(['uuid', 'name']),
                'datastore' => $storage->datastore,
                'available' => $storage->is_available,
                'use_for_backups' => $storage->use_for_backups || ($rows[$key]['use_for_backups'] ?? false),
                'total_bytes' => $storage->total_bytes,
                'used_bytes' => $storage->used_bytes,
                'backups' => (int) $here->sum('amount'),
                'backup_bytes' => (int) $here->sum('bytes'),
                'checked_at' => self::iso($here->pluck('checked_at')->filter()->min()),
            ];
        }

        return array_values($rows);
    }

    private static function iso(mixed $time): ?string
    {
        return is_string($time) ? now()->parse($time)->toIso8601String() : null;
    }
}
