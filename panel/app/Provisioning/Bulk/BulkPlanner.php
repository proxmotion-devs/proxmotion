<?php

declare(strict_types=1);

namespace App\Provisioning\Bulk;

use App\Domain\Servers\ListedPowerStates;
use App\Enums\BulkOperationKind;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Provisioning\Moves\DiskMover;
use App\Provisioning\Moves\ServerMover;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Placement\NodePlacer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Says for each server of a bulk operation where it would go, counting the
 * servers planned before it, so together they fit (docs/adr/0093 §2). It
 * reserves nothing: every move is checked again when it starts.
 */
final class BulkPlanner
{
    /** @var array<int, array{cpu_cores: float|null, memory_mib: float|null, servers: int|null}> */
    private array $capacity = [];

    /** @var array<string, float> MiB still free per storage; a shared one counts once per cluster */
    private array $room = [];

    public function __construct(
        private readonly NodePlacer $placer,
        private readonly ListedPowerStates $powerStates,
    ) {}

    /**
     * @param  Collection<int, Server>  $servers
     * @return list<PlannedItem> in the order of $servers
     */
    public function plan(BulkSpec $spec, Collection $servers): array
    {
        $servers->loadMissing(['node.storages', 'cluster', 'storage.node', 'ipAddresses.pool']);
        $power = $this->powerStates->read($servers);

        if ($spec->kind === BulkOperationKind::Power) {
            return array_values($servers->map(fn (Server $server) => $this->planPower($spec, $server, $power[$server->uuid] ?? null))->all());
        }

        $nodes = $spec->kind === BulkOperationKind::Move ? self::destinations($spec, $servers) : new Collection;
        $this->capacity = $this->placer->preloadNodeCapacities($nodes);
        $this->room = [];
        $free = $this->placer->preloadStorageFreeMib($nodes);

        foreach ($nodes as $node) {
            foreach ($node->storages as $storage) {
                $this->room[self::key($storage, $node)] ??= (float) ($free[$storage->id] ?? 0);
            }
        }

        $planned = [];

        // The largest first: small servers still fit into what is left.
        foreach ($servers->sortByDesc(fn (Server $server) => [$server->memory_mib, $server->disk_mib]) as $server) {
            $state = $power[$server->uuid] ?? null;
            $planned[$server->id] = $spec->kind === BulkOperationKind::Move
                ? $this->planMove($spec, $server, $state, $nodes)
                : $this->planDisk($spec, $server, $state);
        }

        return array_values($servers->map(fn (Server $server) => $planned[$server->id])->all());
    }

    /**
     * The nodes servers may go to: the chosen one, else every online node of
     * their clusters that is not in maintenance.
     *
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, Node>
     */
    public static function destinations(BulkSpec $spec, Collection $servers): Collection
    {
        return Node::query()->inScope()
            ->when(
                $spec->target !== null,
                fn ($query) => $query->whereKey($spec->target?->id),
                fn ($query) => $query->whereIn('cluster_id', $servers->pluck('cluster_id')->unique()->values()->all())
                    ->where('status', NodeStatus::Online)
                    ->where('is_maintenance', false)
                    ->when($spec->sourceNode !== null, fn ($query) => $query->whereKeyNot($spec->sourceNode?->id)),
            )
            ->with(['cluster', 'bridges', 'storages' => fn (HasMany $query) => $query->where('is_available', true)])
            ->orderBy('name')
            ->get();
    }

    private function planPower(BulkSpec $spec, Server $server, ?string $power): PlannedItem
    {
        $refusal = match (true) {
            $server->status !== ServerStatus::Active => 'Only an active server takes power actions.',
            self::isBusy($server) => 'Another task is still running for this server.',
            $spec->action === PowerAction::Start && $power === 'running' => 'The server is already running.',
            $spec->action !== PowerAction::Start && $power === 'stopped' => 'The server is already off.',
            default => null,
        };

        return new PlannedItem($server, $power, $refusal);
    }

    /** @param Collection<int, Node> $nodes */
    private function planMove(BulkSpec $spec, Server $server, ?string $power, Collection $nodes): PlannedItem
    {
        $refusal = match (true) {
            $server->network_model === NetworkModel::Nat => 'Servers with this network model cannot be moved.',
            default => ServerMover::serverRefusal($server),
        };

        if ($refusal === null && ! $spec->routedConfirmed && ServerMover::hasRoutedAddresses($server)) {
            $refusal = 'Confirm that the provider routes the addresses of this server to the new node.';
        }

        if ($refusal !== null) {
            return new PlannedItem($server, $power, $refusal);
        }

        $bridges = array_values(array_unique(array_map(strval(...), array_column((new NetworkCards)->cards($server), 'bridge'))));
        $best = null;
        $reason = null;

        foreach ($nodes as $node) {
            $choice = $this->fit($spec, $server, $node, $bridges);

            if (is_array($choice)) {
                // With one node the reason says what is wrong with it.
                $reason = $choice;

                continue;
            }

            $left = $this->capacity[$node->id]['memory_mib'] ?? PHP_INT_MAX;

            if ($best === null || $left > $best[2]) {
                $best = [$node, $choice, $left];
            }
        }

        if ($best === null) {
            [$message, $parameters] = $spec->target !== null && $reason !== null
                ? $reason
                : ['No other node of the cluster has room, the networks and a matching storage for this server.', []];

            return new PlannedItem($server, $power, $message, $parameters);
        }

        [$node, $storage] = $best;
        $copies = ! self::staysOn($server, $node, $storage);
        $this->take($server, $node, $copies ? $storage : null);

        return new PlannedItem($server, $power, node: $node, storage: $storage->name, copiesDisk: $copies, keepsVmid: $node->cluster_id === $server->cluster_id);
    }

    /**
     * @param  list<string>  $bridges  the bridges the server's network cards need
     * @return Storage|array{string, array<string, string>} the storage its disk goes to, or why the node cannot take it
     */
    private function fit(BulkSpec $spec, Server $server, Node $node, array $bridges): Storage|array
    {
        if ($node->id === $server->node_id) {
            return ['The server is already on this node.', []];
        }

        if ($node->cluster_id !== $server->cluster_id) {
            if ($spec->target === null) {
                return ['The node is in another cluster.', []];
            }

            // Another location means new addresses: one server at a time, on its own page.
            if ($node->cluster->location_id !== $server->location_id) {
                return ['The node is in another location: move the server there from its own page.', []];
            }

            if (($refusal = ServerMover::clusterRefusal($server, $node->cluster)) !== null) {
                return [$refusal, []];
            }
        }

        if (! $node->cluster->is_active) {
            return ['The chosen node is not in an active cluster.', []];
        }

        if (($problem = $node->cluster->guestFirewallProblem()) !== null) {
            return [$problem, []];
        }

        if ($node->status !== NodeStatus::Online) {
            return ['The chosen node is not online.', []];
        }

        foreach ($bridges as $bridge) {
            if (! $node->bridges->contains(fn ($candidate) => $candidate->name === $bridge && $candidate->is_active)) {
                return ['The chosen node does not have the bridge :bridge.', ['bridge' => $bridge]];
            }
        }

        $free = $this->capacity[$node->id];

        if (($free['servers'] !== null && $free['servers'] < 1)
            || ($free['cpu_cores'] !== null && $free['cpu_cores'] < $server->cpu_cores)
            || ($free['memory_mib'] !== null && $free['memory_mib'] < $server->memory_mib)) {
            return ['The chosen node does not have enough free CPU, memory or server slots for this server.', []];
        }

        $kept = $node->storages->first(fn (Storage $storage) => self::staysOn($server, $node, $storage));

        if ($kept !== null) {
            return $spec->storage === null || $spec->storage === $kept->name
                ? $kept
                : ['The disk stays on the shared storage :storage, which the chosen node has too: within a cluster Proxmox moves only disks on local storage.', ['storage' => $kept->name]];
        }

        $storage = $node->storages
            ->filter(fn (Storage $storage) => $storage->supportsVmDisks()
                && ($spec->storage === null ? $storage->use_for_servers : $storage->name === $spec->storage)
                && ($server->storage === null || $server->storage->copiesTo($storage))
                && ($this->room[self::key($storage, $node)] ?? 0) >= $server->disk_mib)
            ->sortByDesc(fn (Storage $storage) => $this->room[self::key($storage, $node)] ?? 0)
            ->first();

        return $storage ?? ['No storage of the chosen node takes this server\'s disk: it needs :size GB on a storage of a matching type.', ['size' => (string) (int) ceil($server->disk_mib / 1024)]];
    }

    private function planDisk(BulkSpec $spec, Server $server, ?string $power): PlannedItem
    {
        $refusal = DiskMover::unavailable($server);

        if ($refusal !== null || self::isBusy($server)) {
            return new PlannedItem($server, $power, $refusal?->getMessage() ?? 'Another task is still running for this server.', $refusal?->replacements() ?? []);
        }

        if ($spec->storage !== null && $server->storage?->name === $spec->storage) {
            return new PlannedItem($server, $power, 'The disk is already on this storage.');
        }

        $targets = $server->node->storages->filter(fn (Storage $storage) => $storage->is_available
            && $storage->supportsVmDisks()
            && $storage->id !== $server->storage_id
            && ($spec->storage === null ? $storage->use_for_servers : $storage->name === $spec->storage));

        if ($targets->isEmpty()) {
            return new PlannedItem($server, $power, $spec->storage === null
                ? 'Its node has no other storage that takes VM disks.'
                : 'Its node does not have the storage :storage for VM disks.', $spec->storage === null ? [] : ['storage' => $spec->storage]);
        }

        foreach ($targets as $storage) {
            // What is really free, less the copies already on their way there.
            $this->room[self::key($storage, $server->node)] ??= $storage->freeBytes() === null
                ? 0.0
                : $storage->freeBytes() / 1024 ** 2 - DiskMover::queuedTo($storage);
        }

        $storage = $targets->sortByDesc(fn (Storage $storage) => $this->room[self::key($storage, $server->node)])->first();
        $key = $storage === null ? null : self::key($storage, $server->node);

        if ($storage === null || $key === null || $this->room[$key] < $server->disk_mib) {
            return new PlannedItem($server, $power, 'The storage :storage has too little free room for the server\'s disk.', ['storage' => (string) $storage?->name]);
        }

        $this->room[$key] -= $server->disk_mib;

        return new PlannedItem($server, $power, node: $server->node, storage: $storage->name, copiesDisk: true);
    }

    private function take(Server $server, Node $node, ?Storage $storage): void
    {
        $free = $this->capacity[$node->id];
        $this->capacity[$node->id] = [
            'cpu_cores' => $free['cpu_cores'] === null ? null : $free['cpu_cores'] - $server->cpu_cores,
            'memory_mib' => $free['memory_mib'] === null ? null : $free['memory_mib'] - $server->memory_mib,
            'servers' => $free['servers'] === null ? null : $free['servers'] - 1,
        ];

        if ($storage !== null) {
            $this->room[self::key($storage, $node)] -= $server->disk_mib;
        }
    }

    /** Whether the disk is on this shared storage already, so only the memory moves. */
    private static function staysOn(Server $server, Node $node, Storage $storage): bool
    {
        return $server->storage !== null && $server->storage->is_shared && $storage->is_shared
            && $storage->name === $server->storage->name && $node->cluster_id === $server->cluster_id;
    }

    private static function key(Storage $storage, Node $node): string
    {
        return $storage->is_shared ? "shared:{$node->cluster_id}:{$storage->name}" : "local:{$storage->id}";
    }

    private static function isBusy(Server $server): bool
    {
        return $server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists();
    }
}
