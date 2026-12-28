<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\NodeStatus;
use App\Enums\StorageHealth;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\SanLun;
use App\Models\SanSession;
use App\Models\Storage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * The SAN storage page: every LUN once per cluster, with the nodes that reach it (docs/adr/0105).
 *
 * @phpstan-import-type HealthProblem from Storage
 */
final class SanOverview
{
    private const int PER_PAGE = 25;

    /** A node whose last reading is older than this is not trusted to be up to date. */
    private const int STALE_MINUTES = 60;

    /**
     * @param  array{state: string, transport: string|null, cluster: string|null, search: string|null}  $filters
     * @return array<string, mixed>
     */
    public function page(array $filters): array
    {
        $clusters = Cluster::query()->inScope()->orderBy('name')->get(['id', 'uuid', 'name'])->keyBy('id');
        $nodes = Node::query()->inScope()->whereIn('cluster_id', $clusters->keys())->orderBy('name')
            ->get(['id', 'uuid', 'name', 'cluster_id', 'status', 'system', 'san_read_at'])->keyBy('id');
        $luns = SanLun::query()->inScope()->whereIn('node_id', $nodes->keys())->orderBy('wwid')->get()
            ->groupBy(fn (SanLun $lun): string => $nodes->get($lun->node_id)?->cluster_id.':'.strtolower($lun->wwid));

        $counts = ['all' => 0, 'attention' => 0, 'unused' => 0, 'missing' => 0];
        $summary = ['single_path' => 0, 'size_bytes' => 0];
        $transports = $rows = [];

        foreach ($luns as $group) {
            $first = $group->first(fn (SanLun $lun): bool => $lun->is_present)
                ?? $group->first(fn (SanLun $lun): bool => $lun->devpath !== null) ?? $group->first();
            $cluster = $first === null ? null : $clusters->get($nodes->get($first->node_id)?->cluster_id);
            if ($first === null || $cluster === null) {
                continue;
            }

            $health = StorageHealth::worst($group->map(fn (SanLun $lun): StorageHealth => $lun->health));
            $present = $group->filter(fn (SanLun $lun): bool => $lun->is_present);
            $single = $present->contains(fn (SanLun $lun): bool => $lun->paths_active !== null
                && ($lun->paths_active < 2 || in_array($lun->multipath, ['none', 'pending'], true)));
            $flags = [
                'all' => true,
                'attention' => $health->rank() > 0,
                'unused' => ! $group->contains(fn (SanLun $lun): bool => $lun->in_use || $lun->expected_by !== null),
                'missing' => $present->count() < $group->count(),
            ];
            foreach (array_keys($counts) as $flag) {
                $counts[$flag] += (int) $flags[$flag];
            }
            $summary['single_path'] += (int) $single;
            $summary['size_bytes'] += (int) $first->size_bytes;
            if ($first->transport !== null) {
                $transports[$first->transport] = true;
            }

            $text = $group->flatMap(fn (SanLun $lun): array => [$lun->wwid, $lun->alias, $lun->target, $lun->storage, $lun->volume_group, $lun->expected_by])->filter()->implode("\n");
            if (! ($flags[$filters['state']] ?? false)
                || ($filters['transport'] !== null && $first->transport !== $filters['transport'])
                || ($filters['cluster'] !== null && $cluster->uuid !== $filters['cluster'])
                || ($filters['search'] !== null && mb_stripos($text, $filters['search']) === false)) {
                continue;
            }

            $rows[] = ['lun' => $first, 'group' => $group, 'cluster' => $cluster, 'health' => $health, 'single' => $single];
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $data = collect($rows)->sortByDesc(fn (array $row): int => $row['health']->rank())->forPage($page, self::PER_PAGE)
            ->map(fn (array $row): array => [
                ...$row['lun']->only(['wwid', 'alias', 'transport', 'vendor', 'model', 'serial', 'size_bytes', 'usage', 'in_use', 'detail', 'volume_group', 'target', 'unit', 'multipath']),
                'id' => $row['lun']->id,
                'cluster' => $row['cluster']->only(['uuid', 'name']),
                'storages' => $row['group']->flatMap(fn (SanLun $lun): array => [$lun->storage, $lun->expected_by])->filter()->unique()->values(),
                'nodes' => $row['group']->map(fn (SanLun $lun): array => self::node($lun, $nodes->get($lun->node_id)))->sortBy('name')->values(),
                'single_path' => $row['single'],
                'health' => $row['health']->value,
                'health_problems' => self::problems($row['group']),
            ])->values();

        return [
            'luns' => (new LengthAwarePaginator($data, count($rows), self::PER_PAGE, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ]))->withQueryString(),
            'counts' => $counts,
            'summary' => $summary,
            'sessions' => self::sessions($nodes, $clusters, $filters['cluster']),
            'supported' => $nodes->contains(fn (Node $node): bool => SanInventory::supported($node)),
            'transports' => collect($transports)->keys()->sort()->values(),
            'filters' => $filters,
            'clusters' => $clusters->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private static function node(SanLun $lun, ?Node $node): array
    {
        return [
            'id' => $lun->id,
            'uuid' => $node?->uuid,
            'name' => $node?->name,
            'state' => match (true) {
                ! $lun->is_present => 'missing',
                $node?->status !== NodeStatus::Online => 'offline',
                $node->san_read_at === null || $node->san_read_at->lt(now()->subMinutes(self::STALE_MINUTES)) => 'stale',
                default => 'read',
            },
            'devpath' => $lun->devpath,
            'active' => $lun->paths_active,
            'wanted' => $lun->wantedPaths(),
            'paths' => $lun->paths,
            'missing_since' => $lun->missing_since?->toIso8601String(),
            // A row the panel only keeps because a shared storage needs the LUN comes back at the next sync.
            'forgettable' => ! $lun->is_present && $lun->expected_by === null,
        ];
    }

    /**
     * @param  Collection<int, SanLun>  $group
     * @return list<HealthProblem>
     */
    private static function problems(Collection $group): array
    {
        return array_values($group->sortByDesc(fn (SanLun $lun): int => $lun->health->rank())
            ->flatMap(fn (SanLun $lun): array => $lun->health_problems ?? [])
            ->unique(fn (array $problem): string => (string) json_encode($problem))->all());
    }

    /**
     * @param  Collection<int, Node>  $nodes
     * @param  Collection<int, Cluster>  $clusters
     * @return list<array<string, mixed>>
     */
    private static function sessions(Collection $nodes, Collection $clusters, ?string $cluster): array
    {
        $groups = [];

        foreach (SanSession::query()->inScope()->whereIn('node_id', $nodes->keys())->orderBy('target')->orderBy('portal')->get() as $session) {
            $node = $nodes->get($session->node_id);
            $owner = $node === null ? null : $clusters->get($node->cluster_id);
            if ($node === null || $owner === null || ($cluster !== null && $owner->uuid !== $cluster)) {
                continue;
            }

            $key = "{$owner->id}\0{$session->target}\0{$session->portal}";
            $groups[$key] ??= ['key' => sha1($key), 'cluster' => $owner->name, 'target' => $session->target, 'portal' => $session->portal, 'storage' => null, 'nodes' => []];
            $groups[$key]['storage'] ??= $session->storage;
            $groups[$key]['nodes'][] = ['uuid' => $node->uuid, 'name' => $node->name, 'state' => $session->state, 'luns' => $session->lun_count];
        }

        return array_values($groups);
    }
}
