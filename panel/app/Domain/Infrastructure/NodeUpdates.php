<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Jobs\SyncCluster;
use App\Models\Cluster;
use App\Models\Node;
use Illuminate\Support\Collection;

/**
 * The pending updates of the nodes, as the sync read them (docs/adr/0099).
 * The panel lists them; installing and restarting stay the administrator's.
 */
final readonly class NodeUpdates
{
    /**
     * The clusters with their nodes and the packages those nodes run in different versions.
     *
     * @return list<array<string, mixed>>
     */
    public function clusters(?string $cluster = null): array
    {
        return array_values(self::nodes($cluster)
            ->groupBy('cluster_id')
            ->map(fn (Collection $nodes): array => [
                'uuid' => $nodes->firstOrFail()->cluster->uuid,
                'name' => $nodes->firstOrFail()->cluster->name,
                'nodes' => array_values($nodes->map(self::describe(...))->all()),
                'differences' => self::differences($nodes),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->all());
    }

    /**
     * One node with its packages and repositories.
     *
     * @return array<string, mixed>|null
     */
    public function node(string $uuid): ?array
    {
        $node = Node::query()->inScope()->with(['cluster', 'packageReport'])->where('uuid', $uuid)->first();

        return $node === null ? null : [
            ...self::describe($node),
            'updates' => $node->packageReport->updates ?? [],
            'repositories' => $node->packageReport->repositories ?? [],
            'problems' => $node->packageReport->problems ?? [],
        ];
    }

    /**
     * Have the next syncs read the packages again, and start them.
     */
    public function readAgain(?string $cluster = null): void
    {
        $nodes = self::nodes($cluster)->filter(fn (Node $node): bool => $node->cluster->is_active);

        foreach ($nodes as $node) {
            $node->forceFill(['system' => [...($node->system ?? []), 'packages_at' => null]])->save();
        }

        $nodes->map(fn (Node $node): Cluster => $node->cluster)->unique('id')->each(fn (Cluster $cluster) => SyncCluster::dispatch($cluster));
    }

    /**
     * @return Collection<int, Node>
     */
    private static function nodes(?string $cluster): Collection
    {
        return Node::query()->inScope()
            ->whereHas('cluster', fn ($query) => $query->whereNull('deleted_at')->when($cluster !== null, fn ($query) => $query->where('uuid', $cluster)))
            ->with(['cluster', 'packageReport'])
            ->orderBy('name')
            ->get()
            ->toBase();
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(Node $node): array
    {
        $system = NodeSystemReader::describe($node);
        $report = $node->packageReport;

        return [
            'uuid' => $node->uuid,
            'name' => $node->name,
            'cluster' => $node->cluster->name,
            'status' => $node->status->value,
            'manager' => $system['manager'],
            'debian' => $system['debian'],
            'kernel' => $system['kernel'],
            'newer_kernel' => $system['newer_kernel'],
            'error' => $system['error'],
            'pending' => $report?->updates_count,
            'pending_by_origin' => array_count_values(array_map(fn (array $update): string => $update['origin'] ?? '', $report->updates ?? [])),
            'has_problems' => ($report->problems ?? []) !== [],
            'refreshed_at' => $report?->refreshed_at?->toIso8601String(),
            'refresh_failed' => $report->refresh_failed ?? false,
            'read_at' => $report?->read_at->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, Node>  $nodes  of one cluster
     * @return list<array{name: string, versions: list<array{version: string, nodes: list<string>}>}>
     */
    private static function differences(Collection $nodes): array
    {
        $packages = [];

        foreach ($nodes as $node) {
            foreach ($node->packageReport->installed ?? [] as $name => $version) {
                $packages[$name][$version][] = $node->name;
            }
        }

        $differences = [];
        ksort($packages);

        foreach ($packages as $name => $versions) {
            if (count($versions) > 1) {
                uksort($versions, fn (string $a, string $b): int => version_compare($b, $a));
                $differences[] = [
                    'name' => $name,
                    'versions' => array_map(fn (string|int $version, array $names): array => ['version' => (string) $version, 'nodes' => $names], array_keys($versions), array_values($versions)),
                ];
            }
        }

        return $differences;
    }
}
