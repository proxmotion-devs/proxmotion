<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Capacity\CapacityForecasts;
use App\Domain\Capacity\Forecast;
use App\Domain\Dashboard\Overview;
use App\Enums\CapacityResource;
use App\Enums\NodeStatus;
use App\Enums\StorageHealth;
use App\Models\Backup;
use App\Models\CapacitySample;
use App\Models\CephCluster;
use App\Models\Cluster;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\NodePool;
use App\Models\SanLun;
use App\Models\Storage;
use App\Support\Time\PanelTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The page *Storage*: every storage, what is wrong anywhere below it, and the
 * way to each part (docs/adr/0108). It reads what the sync already recorded
 * and asks Proxmox nothing.
 *
 * @phpstan-import-type HealthProblem from Storage
 *
 * @phpstan-type Trouble array{section: string, name: string, place: string, health: string, problems: list<HealthProblem>, href: string}
 */
final class StorageCenter
{
    private const int HISTORY_DAYS = 90;

    /** A storage nobody could read for longer leaves the history. */
    private const int CARRY_DAYS = 7;

    private const int TROUBLES = 50;

    public function __construct(private readonly CapacityForecasts $forecasts) {}

    /** @return array<string, mixed> */
    public function page(?Cluster $cluster, ?Node $node, bool $backups): array
    {
        $clusterId = $node->cluster_id ?? $cluster?->id;
        $nodes = Node::query()->inScope()->whereHas('cluster', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->when($clusterId !== null, fn (Builder $query) => $query->where('cluster_id', $clusterId))
            ->when($node !== null, fn (Builder $query) => $query->whereKey($node?->id))
            ->with('cluster:id,uuid,name,is_active,last_sync_error,ceph_health,ceph_checks')->orderBy('name')->get();
        $overview = (new Overview($nodes))->storage();
        // Storages Proxmox no longer lists stay in the panel for the records that name them.
        $listed = array_values(array_filter($overview['storages'], fn (array $row): bool => $row['is_available'] || $row['server_count'] > 0 || self::bad($row['health'])));
        // Also of removed nodes: the figures of a shared storage may be kept under the row of one.
        $models = Storage::query()->whereIn('node_id', Node::withTrashed()->whereIn('cluster_id', $nodes->pluck('cluster_id')->unique()->all())->select('id'))
            ->with('node:id,uuid,name,cluster_id')->get(['id', 'node_id', 'name', 'type', 'is_shared'])->keyBy('id');
        $clusters = $nodes->pluck('cluster')->keyBy('id');
        $key = fn (Storage $storage): string => $storage->is_shared ? "{$storage->node->cluster_id}:{$storage->name}" : "id:{$storage->id}";
        /** @var array<string, Forecast> $forecasts */
        $forecasts = [];
        foreach ($this->forecasts->visible() as $row) {
            $storage = $row['forecast']->resource === CapacityResource::DiskUsed ? $models->get($row['forecast']->subjectId) : null;
            if ($storage !== null) {
                $forecasts[$key($storage)] = $row['forecast'];
            }
        }

        // Of other nodes the panel only has old readings: a cluster that stops
        // answering leaves its nodes online in the database.
        $online = Node::query()->whereIn('cluster_id', $clusters->filter(fn (Cluster $one): bool => $one->is_active && $one->last_sync_error === null)->keys())
            ->where('status', NodeStatus::Online)->pluck('cluster_id', 'id');

        $rows = [];
        $troubles = [];
        $counted = [];
        foreach ($listed as $row) {
            /** @var Storage $storage */
            $storage = $models->get($row['id']);
            /** @var Cluster $of */
            $of = $clusters->get($storage->node->cluster_id);
            $forecast = $forecasts[$key($storage)] ?? null;
            $href = self::storageLink($storage, $of);
            if ($row['same_as'] === null) {
                $counted[$key($storage)] = true;
            }
            $current = $storage->is_shared ? $online->contains($of->id) : $online->has($storage->node_id);
            $rows[] = [
                'id' => $row['id'], 'name' => $row['name'], 'type' => $row['type'], 'shared' => $row['is_shared'],
                'cluster' => $of->only(['uuid', 'name']), 'node' => $row['node'],
                'available' => $row['is_available'], 'total_bytes' => $row['total_bytes'], 'used_bytes' => $row['used_bytes'],
                'allocated_bytes' => $row['allocated_bytes'], 'servers' => $row['server_count'], 'same_as' => $row['same_as'],
                'current' => $current, 'health' => $current ? $row['health']->value : StorageHealth::Unknown->value,
                'health_problems' => $current ? $row['health_problems'] : [],
                'full_in_days' => $forecast?->daysLeft, 'forecast' => $forecast?->state, 'href' => $href,
            ];
            if ($current && self::bad($row['health'])) {
                $troubles[] = [
                    'section' => $storage->isNetworkShare() ? 'network' : 'storages', 'name' => $row['name'],
                    'place' => $of->name.($row['node'] === null ? '' : " · {$row['node']['name']}"),
                    'health' => $row['health']->value, 'problems' => $row['health_problems'], 'href' => $href,
                ];
            }
        }

        array_push($troubles, ...$this->parts($nodes->whereIn('id', $online->keys()), $clusters->only($online->unique()->all()), $node !== null), ...($backups ? $this->backups($clusters, $node) : []));
        usort($troubles, fn (array $a, array $b): int => StorageHealth::from($b['health'])->rank() <=> StorageHealth::from($a['health'])->rank());
        $attention = array_count_values(array_column($troubles, 'section'));
        $filter = array_filter(['cluster' => $node === null ? $cluster?->uuid : null, 'node' => $node?->uuid]);
        $clusterFilter = array_filter(['cluster' => $clusters->count() === 1 && $clusterId !== null ? $clusters->first()?->uuid : null]);
        $ids = $nodes->modelKeys();
        $section = fn (string $name, int $count, string $route, array $query): array => [
            'key' => $name, 'count' => $count, 'attention' => $attention[$name] ?? 0, 'href' => route($route, $query),
        ];

        return [
            'totals' => [
                ...array_intersect_key($overview['totals'], array_flip(['total_bytes', 'used_bytes', 'free_bytes', 'servers', 'allocated_bytes', 'disks', 'disk_bytes'])),
                'storages' => count($rows),
            ],
            'storages' => $rows,
            'troubles' => array_slice($troubles, 0, self::TROUBLES),
            'trouble_count' => count($troubles),
            'sections' => [
                $section('disks', (int) $overview['totals']['disks'], 'admin.node-disks.index', $filter),
                $section('pools', NodePool::query()->whereIn('node_id', $ids)->where('is_present', true)->count(), 'admin.node-pools.index', $filter),
                $section('network', NetworkStorage::query()->inScope()->whereIn('cluster_id', $clusters->keys())->where('is_present', true)->count(), 'admin.network-storages.index', $clusterFilter),
                $section('san', SanLun::query()->whereIn('node_id', $ids)->where('is_present', true)->distinct()->count('wwid'), 'admin.san.index', $clusterFilter),
                $section('ceph', CephCluster::query()->whereIn('cluster_id', $clusters->keys())->count(), 'admin.ceph.index', $clusterFilter),
                ...($backups ? [$section('backups', self::backupsOf($clusters, $node)->count(), 'admin.server-backups.index', $clusterFilter)] : []),
            ],
            'history' => $this->history($models->filter(fn (Storage $storage): bool => isset($counted[$key($storage)]))->map($key)->all()),
            'filters' => ['cluster' => $node === null ? $cluster?->uuid : null, 'node' => $node?->uuid],
            'clusters' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Cluster $one): array => ['value' => $one->uuid, 'label' => $one->name]),
            'node' => $node?->only(['uuid', 'name']),
        ];
    }

    private static function bad(StorageHealth $health): bool
    {
        return in_array($health, [StorageHealth::Warning, StorageHealth::Critical], true);
    }

    private static function storageLink(Storage $storage, Cluster $cluster): string
    {
        return match (true) {
            $storage->isNetworkShare() => route('admin.network-storages.index', ['cluster' => $cluster->uuid, 'search' => $storage->name]),
            $storage->is_shared && in_array($storage->type, ['rbd', 'cephfs'], true) && $cluster->ceph_health !== null => route('admin.ceph.index', ['cluster' => $cluster->uuid]),
            default => route('admin.nodes.show', $storage->node),
        };
    }

    /**
     * What is wrong with disks, pools, LUNs and Ceph, from
     * current readings only: else the node or cluster itself is the trouble.
     *
     * @param  Collection<int, Node>  $nodes  the online ones
     * @param  Collection<int, Cluster>  $clusters  the ones that answer
     * @return list<Trouble>
     */
    private function parts(Collection $nodes, Collection $clusters, bool $oneNode): array
    {
        $online = $nodes->keyBy('id');
        $place = function (int $id) use ($online, $clusters): string {
            /** @var Node $node */
            $node = $online->get($id);

            return $clusters->get($node->cluster_id)?->name." · {$node->name}";
        };
        $bad = [StorageHealth::Warning, StorageHealth::Critical];
        $troubles = [];

        foreach (NodeDisk::query()->whereIn('node_id', $online->keys())->whereIn('health', $bad)->orderBy('devpath')->get() as $disk) {
            $troubles[] = ['section' => 'disks', 'name' => $disk->devpath, 'place' => $place($disk->node_id), 'health' => $disk->health->value,
                'problems' => $disk->health_problems ?? [], 'href' => route('admin.node-disks.index', ['node' => $online->get($disk->node_id)?->uuid, 'state' => 'attention'])];
        }

        foreach (NodePool::query()->whereIn('node_id', $online->keys())->whereIn('health', $bad)->orderBy('name')->get() as $pool) {
            $troubles[] = ['section' => 'pools', 'name' => $pool->name, 'place' => $place($pool->node_id), 'health' => $pool->health->value,
                'problems' => $pool->health_problems ?? [], 'href' => route('admin.node-pools.index', ['node' => $online->get($pool->node_id)?->uuid, 'state' => 'attention'])];
        }

        // One LUN counts once per cluster, by the node that sees it worst.
        $luns = SanLun::query()->whereIn('node_id', $online->keys())->whereIn('health', $bad)->orderBy('id')->get()
            ->sortByDesc(fn (SanLun $lun): int => $lun->health->rank())
            ->unique(fn (SanLun $lun): string => $online->get($lun->node_id)?->cluster_id.':'.strtolower($lun->wwid));
        foreach ($luns as $lun) {
            $troubles[] = ['section' => 'san', 'name' => $lun->label(), 'place' => $place($lun->node_id), 'health' => $lun->health->value,
                'problems' => $lun->health_problems ?? [], 'href' => route('admin.san.index', ['search' => $lun->wwid])];
        }

        // Ceph belongs to the whole cluster.
        foreach ($oneNode ? [] : $clusters as $cluster) {
            $health = StorageHealthCheck::ceph($cluster->ceph_health);
            if (self::bad($health)) {
                $troubles[] = ['section' => 'ceph', 'name' => 'Ceph', 'place' => $cluster->name, 'health' => $health->value,
                    'problems' => array_map(fn (array $check): array => ['severity' => $check['severity'], 'message' => $check['message'], 'replace' => []], $cluster->ceph_checks ?? []),
                    'href' => route('admin.ceph.index', ['cluster' => $cluster->uuid])];
            }
        }

        return $troubles;
    }

    /**
     * @param  Collection<int, Cluster>  $clusters
     * @return list<Trouble>
     */
    private function backups(Collection $clusters, ?Node $node): array
    {
        $troubles = [];
        $found = fn (Builder $query): Collection => $query->toBase()->selectRaw('cluster_id, count(*) as amount')->groupBy('cluster_id')->pluck('amount', 'cluster_id');

        foreach ([
            ['missing', self::backupsOf($clusters, $node)->whereNotNull('missing_since'), ':count backups are no longer on their storage.'],
            ['failed', self::backupsOf($clusters, $node)->where('verified', false), ':count backups failed their verification.'],
        ] as [$state, $query, $message]) {
            foreach ($found($query) as $clusterId => $amount) {
                /** @var Cluster $cluster */
                $cluster = $clusters->get($clusterId);
                $troubles[] = ['section' => 'backups', 'name' => 'Server backups', 'place' => $cluster->name, 'health' => StorageHealth::Critical->value,
                    'problems' => [['severity' => 'critical', 'message' => $message, 'replace' => ['count' => (int) $amount]]],
                    'href' => route('admin.server-backups.index', ['cluster' => $cluster->uuid, 'state' => $state])];
            }
        }

        return $troubles;
    }

    /**
     * @param  Collection<int, Cluster>  $clusters
     * @return Builder<Backup>
     */
    private static function backupsOf(Collection $clusters, ?Node $node): Builder
    {
        return Backup::query()->inScope()->whereIn('cluster_id', $clusters->keys())
            ->when($node !== null, fn (Builder $query) => $query->whereHas('server', fn (Builder $servers) => $servers->where('node_id', $node?->id)));
    }

    /**
     * Used and total space per day, added up over the storages. A day a storage
     * was not read counts its last value.
     *
     * @param  array<int, string>  $storages  the key of each storage by the ids its samples may carry: those of a shared one were kept under changing nodes
     * @return list<array{day: string, used_bytes: int, total_bytes: int}>
     */
    private function history(array $storages): array
    {
        $today = PanelTime::local(now())->startOfDay();
        $first = $today->subDays(self::HISTORY_DAYS);
        $byDay = [];
        foreach (CapacitySample::query()->where('resource', CapacityResource::DiskUsed)->whereIn('subject_id', array_keys($storages))
            ->where('day', '>=', $first->toDateString())->orderBy('day')->orderByDesc('subject_id')->toBase()->get(['day', 'subject_id', 'used', 'capacity']) as $sample) {
            $byDay[substr((string) $sample->day, 0, 10)][$storages[(int) $sample->subject_id]] = [(float) $sample->used, (float) $sample->capacity];
        }

        $history = [];
        /** @var array<string, array{0: float, 1: float, 2: int}> $last */
        $last = [];
        for ($i = 0; $i <= self::HISTORY_DAYS; $i++) {
            $day = $first->addDays($i)->toDateString();
            foreach ($byDay[$day] ?? [] as $id => [$used, $capacity]) {
                $last[$id] = [$used, $capacity, $i];
            }
            $last = array_filter($last, fn (array $one): bool => $i - $one[2] <= self::CARRY_DAYS);
            if ($last !== [] && ! ($i === self::HISTORY_DAYS && ! isset($byDay[$day]))) {
                $history[] = ['day' => $day, 'used_bytes' => (int) (array_sum(array_column($last, 0)) * 1024 ** 2), 'total_bytes' => (int) (array_sum(array_column($last, 1)) * 1024 ** 2)];
            }
        }

        return $history;
    }
}
