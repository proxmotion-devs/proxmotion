<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Enums\IpVersion;
use App\Enums\NodeStatus;
use App\Models\IpPool;
use App\Models\Node;
use App\Models\PlacementGroup;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use App\Provisioning\IpAllocator;
use App\Provisioning\Moves\ServerMover;
use App\Provisioning\Placement\NodePlacer;

/**
 * What the "Move server" dialog offers (docs/adr/0037): every other node with
 * its storages and why it cannot take the server, the placement groups, and
 * the IPv4 pools of other locations for the server's network model; why the
 * server cannot move now, whether it has routed addresses, and its recent moves.
 */
final readonly class MoveOptions
{
    public function __construct(
        private NodePlacer $placer,
        private IpAllocator $ips,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Server $server): array
    {
        $refusal = ServerMover::serverRefusal($server);
        $nodes = Node::query()->inScope()
            ->where('id', '!=', $server->node_id)
            ->whereHas('cluster', fn ($query) => $query->where('is_active', true))
            ->with(['cluster.location:id,uuid,name', 'storages' => fn ($query) => $query->where('is_available', true)->orderBy('name')])
            ->orderBy('name')
            ->get();
        $room = $this->placer->preloadStorageFreeMib($nodes);
        $pools = IpPool::query()
            ->where('location_id', '!=', $server->location_id)
            ->where('version', IpVersion::V4)
            ->where('network_model', $server->network_model)
            ->where('is_active', true)
            ->with('location:id,uuid')
            ->orderBy('name')
            ->get();
        $free = $this->ips->freeIpv4Summaries($pools, 0);

        return [
            'refusal' => $refusal === null ? null : self::translate($refusal),
            'cross_cluster' => ServerMover::crossClusterEnabled(),
            'routed' => ServerMover::hasRoutedAddresses($server),
            'location' => $server->location->uuid,
            'cluster' => $server->cluster->uuid,
            'nodes' => $nodes->map(fn (Node $node) => [
                'value' => $node->uuid,
                'label' => "{$node->name} ({$node->cluster->name})",
                'location' => $node->cluster->location->uuid,
                'location_name' => $node->cluster->location->name,
                'cluster' => $node->cluster->uuid,
                'online' => $node->status === NodeStatus::Online,
                'maintenance' => $node->is_maintenance,
                'refusal' => $this->nodeRefusal($server, $node),
                'storages' => $node->storages
                    ->filter(fn (Storage $storage) => $storage->supportsVmDisks() && $this->takesDisksOf($server, $node, $storage))
                    ->map(fn (Storage $storage) => [
                        'name' => $storage->name,
                        'shared' => $storage->is_shared,
                        'use_for_servers' => $storage->use_for_servers,
                        'free_mib' => max(0, (int) ($room[$storage->id] ?? 0)),
                    ])->values(),
            ])->values(),
            'placementGroups' => PlacementGroup::query()->with('location:id,uuid,name')->orderBy('name')->get()
                ->map(fn (PlacementGroup $group) => [
                    'value' => $group->uuid,
                    'label' => $group->name,
                    'location' => $group->location->uuid,
                    'location_name' => $group->location->name,
                ])->values(),
            'ipv4Pools' => $pools
                ->map(fn (IpPool $pool) => [
                    'value' => $pool->uuid,
                    'label' => "{$pool->name} ({$pool->network})",
                    'location' => $pool->location->uuid,
                    'free' => $free[$pool->id]['free'] ?? 0,
                ])->values(),
            'moves' => $server->moves()->with(['sourceCluster:id,name', 'sourceNode:id,name', 'targetCluster:id,name', 'targetNode:id,name'])->limit(5)->get()
                ->map(fn (ServerMove $move) => [
                    'uuid' => $move->uuid,
                    'kind' => $move->kind,
                    'status' => $move->status,
                    'from' => "{$move->sourceNode->name} ({$move->sourceCluster->name}) · VM {$move->source_vmid}",
                    'to' => "{$move->targetNode->name} ({$move->targetCluster->name}) · VM {$move->target_vmid}",
                    'error' => $move->error,
                    'can_finish' => $move->canFinish(),
                    'created_at' => $move->created_at?->toIso8601String(),
                    'finished_at' => $move->finished_at?->toIso8601String(),
                ])->values(),
        ];
    }

    /**
     * Why the node cannot take the server, or null (capacity is checked on submit).
     */
    private function nodeRefusal(Server $server, Node $node): ?string
    {
        $reason = match (true) {
            $node->status !== NodeStatus::Online => 'The node is not online.',
            default => $node->cluster->guestFirewallProblem() ?? ServerMover::clusterRefusal($server, $node->cluster),
        };

        if ($reason !== null) {
            return self::translate($reason);
        }

        $storageType = NodePlacer::storageTypeRefusal($server, $node);

        return $storageType === null ? null : self::translate(...$storageType);
    }

    /**
     * Whether a move to $node can put the server's disks on $storage. Within
     * the cluster Proxmox leaves disks on shared storage the node has too
     * where they are (its migrate copies local disks only), so that storage
     * is the only one; otherwise one Proxmox can copy them to (Storage::copiesTo()).
     */
    private function takesDisksOf(Server $server, Node $node, Storage $storage): bool
    {
        $source = $server->storage;

        if ($source === null) {
            return true;
        }

        if ($source->is_shared && $node->cluster_id === $server->cluster_id && $node->storages->contains(fn (Storage $candidate) => $candidate->name === $source->name)) {
            return $storage->name === $source->name;
        }

        return $source->copiesTo($storage);
    }

    /**
     * An English key in the administrator's language (the key itself when it has no translation).
     *
     * @param  array<string, string>  $replace
     */
    private static function translate(string $key, array $replace = []): string
    {
        $text = __($key, $replace);

        return is_string($text) ? $text : $key;
    }
}
