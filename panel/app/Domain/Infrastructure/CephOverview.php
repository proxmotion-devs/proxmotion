<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Access\AccessScope;
use App\Models\CephCluster;
use App\Models\Cluster;
use App\Models\Node;
use Illuminate\Support\Collection;

/**
 * The Ceph page: every Ceph cluster in short, one of them in detail (docs/adr/0106).
 */
final class CephOverview
{
    /** Three missed syncs: what is shown is no longer trusted to be up to date. */
    private const int STALE_MINUTES = 15;

    /** @return array<string, mixed> */
    public function page(?string $chosen): array
    {
        $all = CephCluster::query()->inScope()
            ->whereIn('cluster_id', Cluster::query()->inScope()->select('id'))
            ->with('cluster:id,uuid,name,ceph_health,ceph_checks')->get()
            ->sortBy([
                fn (CephCluster $a, CephCluster $b): int => self::rank($b) <=> self::rank($a),
                fn (CephCluster $a, CephCluster $b): int => $a->cluster->name <=> $b->cluster->name,
            ])->values();
        $ceph = $chosen === null ? $all->first() : $all->first(fn (CephCluster $ceph): bool => $ceph->cluster->uuid === $chosen);

        return [
            'clusters' => $all->map(fn (CephCluster $row): array => [
                'uuid' => $row->cluster->uuid, 'name' => $row->cluster->name, 'health' => $row->cluster->ceph_health,
            ]),
            'ceph' => $ceph === null ? null : self::details($ceph),
        ];
    }

    private static function rank(CephCluster $ceph): int
    {
        return StorageHealthCheck::ceph($ceph->cluster->ceph_health)->rank();
    }

    /** @return array<string, mixed> */
    private static function details(CephCluster $ceph): array
    {
        $nodes = Node::query()->inScope()->where('cluster_id', $ceph->cluster_id)->pluck('uuid', 'name');
        // An administrator of some nodes sees the whole's figures, but no other node's OSDs and services.
        $everything = AccessScope::current()->unrestricted
            || Node::query()->where('cluster_id', $ceph->cluster_id)->count() === $nodes->count();
        $mine = fn (array $rows): array => array_values(array_map(
            fn (array $row): array => [...$row, 'node' => $nodes->get($row['host'] ?? '')],
            array_filter($rows, fn (array $row): bool => $everything || $nodes->has($row['host'] ?? '')),
        ));

        return [
            'uuid' => $ceph->cluster->uuid,
            'name' => $ceph->cluster->name,
            'health' => $ceph->cluster->ceph_health,
            'checks' => $ceph->cluster->ceph_checks ?? [],
            'fsid' => $ceph->fsid,
            'has_manager' => $ceph->has_manager,
            'complete' => $everything,
            'figures' => $ceph->figures,
            'flags' => $ceph->flags,
            'daemons' => $mine($ceph->daemons),
            'file_systems' => $ceph->file_systems,
            'osds' => $mine($ceph->osds),
            'pools' => $ceph->pools,
            'versions' => Collection::make([...$ceph->osds, ...$ceph->daemons])->pluck('version')->filter()->unique()
                ->sort(fn (string $a, string $b): int => version_compare($a, $b))->values(),
            'read_at' => $ceph->status_read_at?->toIso8601String(),
            'usage_read_at' => $ceph->usage_read_at?->toIso8601String(),
            'stale' => $ceph->status_read_at === null || $ceph->status_read_at->lt(now()->subMinutes(self::STALE_MINUTES)),
            'usage_stale' => $ceph->usage_read_at === null || $ceph->usage_read_at->lt(now()->subMinutes(self::STALE_MINUTES)),
        ];
    }
}
