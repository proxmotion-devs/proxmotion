<?php

declare(strict_types=1);

namespace App\Provisioning\Placement;

use App\Enums\NodeStatus;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\PlacementGroup;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use App\Models\Task;
use App\Provisioning\Exceptions\BulkPlacementBusy;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\ServerSpec;
use Closure;
use Illuminate\Support\Collection;

/**
 * Picks the least-used node in a location that can host a server.
 *
 * A node qualifies when it is online, not in maintenance, belongs to an active
 * cluster, has the OS template, has the bridge the server's network uses, and
 * still has room for the server's CPU, memory and disk after over-commit.
 *
 * Clusters whose datacenter firewall or ebtables the last sync found off are
 * skipped, since their VM firewalls would stop no spoofing (docs/adr/0033).
 *
 * Administrators may also choose the node, and optionally its storage: the
 * same checks apply to that node, except that a node in maintenance may be
 * chosen (maintenance only keeps automatic placement away from it).
 * Placement groups (docs/adr/0020) limit both to their nodes and storages.
 */
final class NodePlacer
{
    /** A node without the OS template's Proxmox template can only take a clone of one on shared storage, onto shared storage (ProxmoxTemplate::clonableTo()). */
    public const string REMOTE_TEMPLATE = 'The OS template is on another node of the cluster, and Proxmox clones it to the chosen node only when the template and the server\'s disk are both on shared storage: copy the template to that node, or keep both on shared storage.';

    /** The same when every node with room lacks the template and has only local storage. */
    public const string REMOTE_TEMPLATE_ANYWHERE = 'No node with room for this server has the OS template, and Proxmox clones a template to another node only from shared storage onto shared storage: copy the template to those nodes, or keep it and the disks on shared storage.';

    /**
     * @throws ProvisioningException
     */
    public function place(Location $location, ServerSpec $spec, OsTemplate $osTemplate, string $bridge, PlacementRules $rules = new PlacementRules): Placement
    {
        if ($rules->node !== null) {
            return $this->placeOn($rules->node, $location, $spec, $osTemplate, $bridge, $rules);
        }

        $templates = $osTemplate->proxmoxTemplates()
            ->whereHas('cluster', fn ($query) => $query->where('location_id', $location->id)->where('is_active', true))
            // onSharedStorage() reads the storages of each template's node.
            ->with(['cluster', 'node.storages'])
            ->get();

        if ($templates->isEmpty()) {
            throw ProvisioningException::noTemplate();
        }

        // Anti-spoofing only works where the datacenter firewall does (docs/adr/0033).
        $templates = $templates->filter(fn (ProxmoxTemplate $template) => $template->cluster->guestFirewallProblem() === null)->values();

        if ($templates->isEmpty()) {
            throw ProvisioningException::firewallOff();
        }

        $nodes = Node::query()->inScope()
            ->whereIn('cluster_id', $templates->pluck('cluster_id')->unique())
            ->where('status', NodeStatus::Online)
            ->where('is_maintenance', false)
            ->when($rules->groups !== null, fn ($query) => $query->whereIn('id', PlacementGroup::nodeIdsOf($rules->groups ?? collect())))
            ->with(['storages', 'bridges'])
            ->get();

        $candidates = [];
        $onlyRemoteTemplate = false;

        foreach ($nodes as $node) {
            // Without the template on the node itself, only a template on shared storage can be
            // cloned to it, and only onto shared storage (ProxmoxTemplate::clonableTo()).
            $local = $templates->firstWhere('node_id', $node->id);
            $remote = $local === null ? $this->sharedTemplate($templates, $node) : null;
            $storage = $local === null && $remote === null ? null : $this->pickStorage($node, $spec, $rules->groups, sharedOnly: $local === null);

            if ($storage === null || (! $this->hasBridge($node, $bridge) || collect($rules->bridges)->contains(fn (string $required) => ! $this->hasBridge($node, $required))) || ! $this->fits($node, $spec)) {
                $onlyRemoteTemplate = $onlyRemoteTemplate
                    || ($local === null && $storage === null && $this->hasBridge($node, $bridge) && $this->fits($node, $spec) && $this->pickStorage($node, $spec, $rules->groups) !== null);

                continue;
            }

            $candidates[] = [
                'placement' => new Placement($node, $storage, $this->pickTemplate($templates, $node)),
                'score' => $this->memoryUsageAfter($node, $spec),
            ];
        }

        if ($candidates === []) {
            throw match (true) {
                $onlyRemoteTemplate => new ProvisioningException(self::REMOTE_TEMPLATE_ANYWHERE),
                $rules->groups === null => ProvisioningException::noCapacity(),
                default => ProvisioningException::noGroupCapacity(),
            };
        }

        usort($candidates, fn (array $a, array $b) => $a['score'] <=> $b['score']);

        foreach ($candidates as $candidate) {
            if (! in_array($candidate['placement']->node->cluster_id, $rules->busyClusters, true)) {
                return $candidate['placement'];
            }
        }

        throw new BulkPlacementBusy;
    }

    /**
     * Places the server on the node an administrator chose, saying exactly
     * why when it does not fit.
     *
     * @throws ProvisioningException
     */
    public function placeContainer(Node $node, Location $location, ServerSpec $spec, string $bridge, PlacementRules $rules): Placement
    {
        return $this->placeOn($node, $location, $spec, null, $bridge, $rules);
    }

    private function placeOn(Node $node, Location $location, ServerSpec $spec, ?OsTemplate $osTemplate, string $bridge, PlacementRules $rules): Placement
    {
        // Fresh from the database: capacity and status may have changed since the node was loaded.
        $node = Node::query()->with(['cluster', 'storages', 'bridges'])->findOrFail($node->id);

        if ($node->cluster->location_id !== $location->id || ! $node->cluster->is_active) {
            throw new ProvisioningException('The chosen node is not in an active cluster of this location.');
        }

        if (($problem = $node->cluster->guestFirewallProblem()) !== null) {
            throw new ProvisioningException($problem);
        }

        if ($rules->groups !== null && ! in_array($node->id, PlacementGroup::nodeIdsOf($rules->groups), true)) {
            throw new ProvisioningException('The chosen node is not in a placement group this package may use.');
        }

        $container = $osTemplate === null;
        $templates = $osTemplate?->proxmoxTemplates()->where('proxmox_templates.cluster_id', $node->cluster_id)->with('node.storages')->get();

        if ($templates?->isEmpty()) {
            throw new ProvisioningException('This OS template is not available on the cluster of the chosen node.');
        }

        if ($container && (! $node->lxc_provisioning_enabled || $node->is_maintenance)) {
            throw new ProvisioningException('LXC provisioning requires an enabled node outside maintenance.');
        }

        if ($node->status !== NodeStatus::Online) {
            throw new ProvisioningException('The chosen node is not online.');
        }

        if ((! $this->hasBridge($node, $bridge) || collect($rules->bridges)->contains(fn (string $required) => ! $this->hasBridge($node, $required)))) {
            throw new ProvisioningException('The chosen node does not have the bridge :bridge.', ['bridge' => $bridge]);
        }

        if (! $this->fits($node, $spec)) {
            throw new ProvisioningException('The chosen node does not have enough free CPU, memory or server slots for this server.');
        }

        $remoteTemplate = $templates !== null && $templates->firstWhere('node_id', $node->id) === null;

        if ($remoteTemplate && $this->sharedTemplate($templates, $node) === null) {
            throw new ProvisioningException(self::REMOTE_TEMPLATE);
        }
        $storage = $rules->storage === null ? $this->pickStorage($node, $spec, $rules->groups, $container, sharedOnly: $remoteTemplate) : $this->chosenStorage($node, $rules->storage, $spec, $container);

        if ($storage === null) {
            throw $remoteTemplate
                ? new ProvisioningException(self::REMOTE_TEMPLATE)
                : new ProvisioningException('No storage of the chosen node that is used for servers has room for this disk.');
        }

        if ($remoteTemplate && ! $storage->is_shared) {
            throw new ProvisioningException(self::REMOTE_TEMPLATE);
        }

        return new Placement($node, $storage, $templates === null ? null : $this->pickTemplate($templates, $node));
    }

    /**
     * Where a server moves (docs/adr/0037 §2): the node an administrator chose
     * (checked like a chosen node of a new server, except that its cluster
     * need not have the server's OS template) or the least used node of a
     * placement group. Never its own node. Only clusters $clusterAllowed
     * accepts are considered. A disk on shared storage that the target node
     * also has stays where it is, so no storage is needed for it.
     *
     * @param  Closure(Cluster): ?string  $clusterAllowed  why a cluster cannot take the server, or null
     *
     * @throws ProvisioningException
     */
    public function placeMove(Server $server, ServerSpec $spec, string $bridge, PlacementRules $rules, Closure $clusterAllowed): MovePlacement
    {
        if ($rules->node !== null) {
            $node = Node::query()->with(['cluster', 'storages', 'bridges'])->findOrFail($rules->node->id);

            if ($node->id === $server->node_id) {
                throw new ProvisioningException('The server is already on this node.');
            }

            if (! $node->cluster->is_active) {
                throw new ProvisioningException('The chosen node is not in an active cluster.');
            }

            if (($problem = $node->cluster->guestFirewallProblem() ?? $clusterAllowed($node->cluster)) !== null) {
                throw new ProvisioningException($problem);
            }

            if ($rules->groups !== null && ! in_array($node->id, PlacementGroup::nodeIdsOf($rules->groups), true)) {
                throw new ProvisioningException('The chosen node is not in the chosen placement group.');
            }

            if ($node->status !== NodeStatus::Online) {
                throw new ProvisioningException('The chosen node is not online.');
            }

            if ((! $this->hasBridge($node, $bridge) || collect($rules->bridges)->contains(fn (string $required) => ! $this->hasBridge($node, $required)))) {
                throw new ProvisioningException('The chosen node does not have the bridge :bridge.', ['bridge' => $bridge]);
            }

            if (! $this->fits($node, $spec)) {
                throw new ProvisioningException('The chosen node does not have enough free CPU, memory or server slots for this server.');
            }

            $kept = $this->keptStorage($server, $node);

            if ($kept !== null && $rules->storage !== null && $rules->storage !== $kept->name) {
                // Proxmox's migrate copies local disks only: one on shared storage stays.
                throw new ProvisioningException('The disk stays on the shared storage :storage, which the chosen node has too: within a cluster Proxmox moves only disks on local storage.', ['storage' => $kept->name]);
            }

            $storage = $kept ?? ($rules->storage === null ? $this->pickStorage($node, $spec, $rules->groups, copiedFrom: $server->storage) : $this->chosenStorage($node, $rules->storage, $spec));

            if ($storage === null) {
                throw new ProvisioningException(...(self::storageTypeRefusal($server, $node) ?? ['No storage of the chosen node that is used for servers has room for this disk.', []]));
            }

            if ($kept === null && $server->storage !== null && ! $server->storage->copiesTo($storage)) {
                throw new ProvisioningException('Proxmox cannot copy the disks from :source (:source_type) to :storage (:type): choose a storage of the same type (LVM-thin and file storages also copy into each other).', [
                    'source' => $server->storage->name,
                    'source_type' => $server->storage->type,
                    'storage' => $storage->name,
                    'type' => $storage->type,
                ]);
            }

            return new MovePlacement($node, $storage);
        }

        if ($rules->groups === null) {
            throw new ProvisioningException('Choose a node or a placement group.');
        }

        $nodes = Node::query()->inScope()
            ->whereIn('id', PlacementGroup::nodeIdsOf($rules->groups))
            ->where('id', '!=', $server->node_id)
            ->where('status', NodeStatus::Online)
            ->where('is_maintenance', false)
            ->whereHas('cluster', fn ($query) => $query->where('is_active', true))
            ->with(['cluster', 'storages', 'bridges'])
            ->get()
            ->filter(fn (Node $node) => $node->cluster->guestFirewallProblem() === null && $clusterAllowed($node->cluster) === null);

        $candidates = [];

        foreach ($nodes as $node) {
            $storage = $this->keptStorage($server, $node) ?? $this->pickStorage($node, $spec, $rules->groups, copiedFrom: $server->storage);

            if ($storage === null || (! $this->hasBridge($node, $bridge) || collect($rules->bridges)->contains(fn (string $required) => ! $this->hasBridge($node, $required))) || ! $this->fits($node, $spec)) {
                continue;
            }

            $candidates[] = ['placement' => new MovePlacement($node, $storage), 'score' => $this->memoryUsageAfter($node, $spec)];
        }

        if ($candidates === []) {
            throw ProvisioningException::noGroupCapacity();
        }

        usort($candidates, fn (array $a, array $b) => $a['score'] <=> $b['score']);

        return $candidates[0]['placement'];
    }

    /**
     * Why no storage of $node can take the server's disks, or null: Proxmox
     * copies them only to a storage of a compatible type (Storage::copiesTo()).
     * A disk on shared storage the node has too stays and needs none.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function storageTypeRefusal(Server $server, Node $node): ?array
    {
        $source = $server->storage;

        if ($source === null || ($source->is_shared && $node->cluster_id === $server->cluster_id && $node->storages->contains(fn (Storage $storage) => $storage->name === $source->name))) {
            return null;
        }

        $fits = $node->storages->contains(fn (Storage $storage) => $storage->is_available && $storage->supportsVmDisks() && $source->copiesTo($storage));

        return $fits ? null : ['The node has no storage Proxmox can copy the disk on :storage (:type) to: it copies disks only to a storage of the same type, or between LVM-thin and file storages.', ['type' => $source->type, 'storage' => $source->name]];
    }

    /**
     * The server's own storage when it is shared and the node of the same
     * cluster has it too: its disk stays where it is.
     */
    private function keptStorage(Server $server, Node $node): ?Storage
    {
        $storage = $server->storage;

        if ($storage === null || ! $storage->is_shared || $node->cluster_id !== $server->cluster_id) {
            return null;
        }

        return $node->storages->first(fn (Storage $candidate) => $candidate->name === $storage->name && $candidate->is_available);
    }

    /**
     * A storage chosen by name. Unlike automatic placement it need not be
     * marked "use for servers", but it must take VM disks and have room.
     *
     * @throws ProvisioningException
     */
    private function chosenStorage(Node $node, string $name, ServerSpec $spec, bool $container = false): Storage
    {
        $storage = $node->storages->firstWhere('name', $name);

        if ($storage === null || ! $storage->is_available || ! ($container ? in_array('rootdir', $storage->content, true) : $storage->supportsVmDisks())) {
            throw new ProvisioningException('The storage :storage of the chosen node is not available for VM disks.', ['storage' => $name]);
        }

        if ($storage->total_bytes === null || $this->freeDiskMib($storage, $node) < $spec->diskMib) {
            throw new ProvisioningException('The storage :storage does not have room for this disk.', ['storage' => $name]);
        }

        return $storage;
    }

    /**
     * What a node can still take after over-commit, as placement counts it:
     * vCPU cores, memory and servers; null where the node sets no limit (or
     * its size is not known yet).
     *
     * @return array{cpu_cores: float|null, memory_mib: float|null, servers: int|null}
     */
    public function freeCapacity(Node $node): array
    {
        $booked = $this->booked($node);

        return [
            'cpu_cores' => $node->cpu_cores === null ? null : $node->cpu_cores * (float) $node->cpu_overcommit - $booked['cpu'],
            'memory_mib' => $node->memory_bytes === null ? null : intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit - $booked['memory_mib'],
            'servers' => $node->max_servers === null ? null : $node->max_servers - $booked['count'],
        ];
    }

    /**
     * Over-committed capacity of a storage minus the disks booked on it.
     */
    public function freeDiskMib(Storage $storage, Node $node): float
    {
        if ($storage->total_bytes === null) {
            return 0.0;
        }

        return intdiv($storage->total_bytes, 1024 ** 2) * (float) $node->disk_overcommit - $this->bookedDiskMib($storage, $node);
    }

    /**
     * Batch equivalent of freeCapacity() for admin listing/creation pages.
     *
     * @param  Collection<int, Node>  $nodes
     * @return array<int, array{cpu_cores: float|null, memory_mib: float|null, servers: int|null}> keyed by node id
     */
    public function preloadNodeCapacities(Collection $nodes): array
    {
        if ($nodes->isEmpty()) {
            return [];
        }

        $nodeIds = $nodes->pluck('id')->all();
        $booked = [];

        foreach (Server::query()->occupying()->whereIn('node_id', $nodeIds)
            ->groupBy('node_id')
            ->selectRaw('node_id, count(*) as servers, coalesce(sum(cpu_cores), 0) as cpu, coalesce(sum(memory_mib), 0) as memory')
            ->toBase()
            ->get() as $row) {
            $booked[(int) $row->node_id] = [
                'count' => (int) $row->servers,
                'cpu' => (int) $row->cpu,
                'memory_mib' => (int) $row->memory,
            ];
        }

        foreach (ServerMove::query()
            ->whereIn('server_moves.target_node_id', $nodeIds)
            ->whereColumn('server_moves.source_node_id', '!=', 'server_moves.target_node_id')
            ->whereNull('server_moves.recorded_at')
            ->where(fn ($q) => $q
                ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhereNotNull('server_moves.settling_at')
                ->orWhere(fn ($failed) => $failed
                    ->where('server_moves.status', ServerMoveStatus::Failed)
                    ->whereNotNull('server_moves.migrated_at')))
            ->join('servers', 'servers.id', '=', 'server_moves.server_id')
            ->where('servers.status', '!=', ServerStatus::Terminated)
            ->groupBy('server_moves.target_node_id')
            ->selectRaw('server_moves.target_node_id as node_id, count(*) as servers, coalesce(sum(servers.cpu_cores), 0) as cpu, coalesce(sum(servers.memory_mib), 0) as memory')
            ->toBase()
            ->get() as $row) {
            $id = (int) $row->node_id;
            $booked[$id] = [
                'count' => ($booked[$id]['count'] ?? 0) + (int) $row->servers,
                'cpu' => ($booked[$id]['cpu'] ?? 0) + (int) $row->cpu,
                'memory_mib' => ($booked[$id]['memory_mib'] ?? 0) + (int) $row->memory,
            ];
        }

        $capacities = [];

        foreach ($nodes as $node) {
            $used = $booked[$node->id] ?? ['count' => 0, 'cpu' => 0, 'memory_mib' => 0];
            $capacities[$node->id] = [
                'cpu_cores' => $node->cpu_cores === null ? null : $node->cpu_cores * (float) $node->cpu_overcommit - $used['cpu'],
                'memory_mib' => $node->memory_bytes === null ? null : intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit - $used['memory_mib'],
                'servers' => $node->max_servers === null ? null : $node->max_servers - $used['count'],
            ];
        }

        return $capacities;
    }

    /**
     * Batch equivalent of freeDiskMib() across all eager-loaded storages on $nodes.
     *
     * @param  Collection<int, Node>  $nodes
     * @return array<int, float> keyed by storage id
     */
    public function preloadStorageFreeMib(Collection $nodes): array
    {
        if ($nodes->isEmpty()) {
            return [];
        }

        $localStorageIds = [];
        $clusterIds = [];
        $sharedNames = [];

        foreach ($nodes as $node) {
            foreach ($node->storages as $storage) {
                if ($storage->total_bytes === null) {
                    continue;
                }

                if ($storage->is_shared) {
                    $clusterIds[] = $node->cluster_id;
                    $sharedNames[] = $storage->name;
                } else {
                    $localStorageIds[] = $storage->id;
                }
            }
        }

        $localBooked = [];
        if ($localStorageIds !== []) {
            foreach (Server::query()->occupying()->whereIn('storage_id', $localStorageIds)
                ->groupBy('storage_id')
                ->selectRaw('storage_id, coalesce(sum(disk_mib), 0) as disk')
                ->toBase()
                ->get() as $row) {
                $localBooked[(int) $row->storage_id] = (int) $row->disk;
            }

            foreach (ServerMove::query()
                ->whereIn('server_moves.target_storage_id', $localStorageIds)
                ->whereNull('server_moves.recorded_at')
                ->where(fn ($q) => $q
                    ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                    ->orWhereNotNull('server_moves.settling_at')
                    ->orWhere(fn ($failed) => $failed
                        ->where('server_moves.status', ServerMoveStatus::Failed)
                        ->whereNotNull('server_moves.migrated_at')))
                ->join('servers', 'servers.id', '=', 'server_moves.server_id')
                ->where('servers.status', '!=', ServerStatus::Terminated)
                ->where(fn ($q) => $q
                    ->whereNull('servers.storage_id')
                    ->orWhereColumn('servers.storage_id', '!=', 'server_moves.target_storage_id'))
                ->groupBy('server_moves.target_storage_id')
                ->selectRaw('server_moves.target_storage_id as storage_id, coalesce(sum(servers.disk_mib), 0) as disk')
                ->toBase()
                ->get() as $row) {
                $localBooked[(int) $row->storage_id] = ($localBooked[(int) $row->storage_id] ?? 0) + (int) $row->disk;
            }
        }

        $sharedBooked = [];
        if ($clusterIds !== []) {
            $clusterIds = array_values(array_unique($clusterIds));
            $sharedNames = array_values(array_unique($sharedNames));

            foreach (Server::query()->occupying()
                ->whereIn('servers.cluster_id', $clusterIds)
                ->join('storages', 'storages.id', '=', 'servers.storage_id')
                ->whereIn('storages.name', $sharedNames)
                ->groupBy('servers.cluster_id', 'storages.name')
                ->selectRaw('servers.cluster_id, storages.name as storage_name, coalesce(sum(servers.disk_mib), 0) as disk')
                ->toBase()
                ->get() as $row) {
                $sharedBooked["{$row->cluster_id}:{$row->storage_name}"] = (int) $row->disk;
            }

            foreach (ServerMove::query()
                ->whereIn('server_moves.target_cluster_id', $clusterIds)
                ->whereNull('server_moves.recorded_at')
                ->where(fn ($q) => $q
                    ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                    ->orWhereNotNull('server_moves.settling_at')
                    ->orWhere(fn ($failed) => $failed
                        ->where('server_moves.status', ServerMoveStatus::Failed)
                        ->whereNotNull('server_moves.migrated_at')))
                ->join('servers', 'servers.id', '=', 'server_moves.server_id')
                ->where('servers.status', '!=', ServerStatus::Terminated)
                ->join('storages as target_s', 'target_s.id', '=', 'server_moves.target_storage_id')
                ->leftJoin('storages as source_s', 'source_s.id', '=', 'server_moves.source_storage_id')
                ->whereIn('target_s.name', $sharedNames)
                ->where(fn ($q) => $q
                    ->whereColumn('server_moves.source_cluster_id', '!=', 'server_moves.target_cluster_id')
                    ->orWhereNull('source_s.id')
                    ->orWhereColumn('source_s.name', '!=', 'target_s.name'))
                ->groupBy('server_moves.target_cluster_id', 'target_s.name')
                ->selectRaw('server_moves.target_cluster_id as cluster_id, target_s.name as storage_name, coalesce(sum(servers.disk_mib), 0) as disk')
                ->toBase()
                ->get() as $row) {
                $key = "{$row->cluster_id}:{$row->storage_name}";
                $sharedBooked[$key] = ($sharedBooked[$key] ?? 0) + (int) $row->disk;
            }
        }

        foreach ($this->pendingDiskReservations() as $row) {
            if (in_array($row['storage_id'], $localStorageIds, true)) {
                $localBooked[$row['storage_id']] = ($localBooked[$row['storage_id']] ?? 0) + $row['extra_mib'];
            }

            $key = "{$row['cluster_id']}:{$row['storage_name']}";
            $sharedBooked[$key] = ($sharedBooked[$key] ?? 0) + $row['extra_mib'];
        }

        $free = [];

        foreach ($nodes as $node) {
            foreach ($node->storages as $storage) {
                if ($storage->total_bytes === null) {
                    $free[$storage->id] = 0.0;

                    continue;
                }

                $booked = $storage->is_shared
                    ? ($sharedBooked["{$node->cluster_id}:{$storage->name}"] ?? 0)
                    : ($localBooked[$storage->id] ?? 0);

                $free[$storage->id] = intdiv($storage->total_bytes, 1024 ** 2) * (float) $node->disk_overcommit - $booked;
            }
        }

        return $free;
    }

    /**
     * Whether the server's node (and storage) can take the server's new
     * resources: only increases are checked, with the same over-commit rules
     * as placement. The server itself is already counted in what is booked.
     */
    public function fitsChange(Server $server, ServerSpec $target): bool
    {
        $node = $server->node;
        $booked = $this->booked($node);
        $extraCpu = max(0, $target->cpuCores - $server->cpu_cores);
        $extraMemory = max(0, $target->memoryMib - $server->memory_mib);
        $extraDisk = max(0, $target->diskMib - $server->disk_mib);

        if ($extraCpu > 0 && $node->cpu_cores !== null && $node->cpu_cores * (float) $node->cpu_overcommit < $booked['cpu'] + $extraCpu) {
            return false;
        }

        if ($extraMemory > 0 && $node->memory_bytes !== null
            && intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit < $booked['memory_mib'] + $extraMemory) {
            return false;
        }

        $storage = $server->storage;

        if ($extraDisk > 0 && $storage !== null && $storage->total_bytes !== null) {
            $capacityMib = intdiv($storage->total_bytes, 1024 ** 2) * (float) $node->disk_overcommit;

            return $capacityMib - $this->bookedDiskMib($storage, $node) >= $extraDisk;
        }

        return true;
    }

    private function fits(Node $node, ServerSpec $spec): bool
    {
        $booked = $this->booked($node);

        if ($node->max_servers !== null && $node->max_servers < $booked['count'] + 1) {
            return false;
        }

        if ($node->cpu_cores !== null && $node->cpu_cores * (float) $node->cpu_overcommit < $booked['cpu'] + $spec->cpuCores) {
            return false;
        }

        return $node->memory_bytes === null
            || intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit >= $booked['memory_mib'] + $spec->memoryMib;
    }

    private function memoryUsageAfter(Node $node, ServerSpec $spec): float
    {
        if (! $node->memory_bytes) {
            return 1.0;
        }

        $capacityMib = intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit;

        return ($this->booked($node)['memory_mib'] + $spec->memoryMib) / max($capacityMib, 1);
    }

    /**
     * The usable storage with the most free (over-committed) space for the disk:
     * one marked "use for servers", or within placement groups one a group of
     * the node allows (docs/adr/0020 §2).
     *
     * @param  Collection<int, PlacementGroup>|null  $groups
     */
    private function pickStorage(Node $node, ServerSpec $spec, ?Collection $groups = null, bool $container = false, bool $sharedOnly = false, ?Storage $copiedFrom = null): ?Storage
    {
        $best = null;
        $bestFree = 0;

        foreach ($node->storages as $storage) {
            $allowed = $groups === null
                ? $storage->use_for_servers
                : $groups->contains(fn (PlacementGroup $group) => $group->allowsStorage($storage));

            if (! $allowed || ($sharedOnly && ! $storage->is_shared) || ! $storage->is_available || ! ($container ? in_array('rootdir', $storage->content, true) : $storage->supportsVmDisks()) || $storage->total_bytes === null || ($copiedFrom !== null && ! $copiedFrom->copiesTo($storage))) {
                continue;
            }

            $free = $this->freeDiskMib($storage, $node);

            if ($free >= $spec->diskMib && $free > $bestFree) {
                $best = $storage;
                $bestFree = $free;
            }
        }

        return $best;
    }

    /**
     * Disk booked on a storage, including servers currently moving onto it.
     * Shared storages appear once per node, so servers on the same storage name
     * anywhere in the cluster count.
     */
    private function bookedDiskMib(Storage $storage, Node $node): int
    {
        $query = Server::query()->occupying();

        if ($storage->is_shared) {
            $query->where('cluster_id', $node->cluster_id)
                ->whereHas('storage', fn ($q) => $q->where('name', $storage->name));
        } else {
            $query->where('storage_id', $storage->id);
        }

        $moves = ServerMove::query()
            ->whereNull('server_moves.recorded_at')
            ->where(fn ($q) => $q
                ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhereNotNull('server_moves.settling_at')
                ->orWhere(fn ($failed) => $failed
                    ->where('server_moves.status', ServerMoveStatus::Failed)
                    ->whereNotNull('server_moves.migrated_at')))
            ->join('servers', 'servers.id', '=', 'server_moves.server_id')
            ->where('servers.status', '!=', ServerStatus::Terminated);

        if ($storage->is_shared) {
            $moves->where('server_moves.target_cluster_id', $node->cluster_id)
                ->whereHas('targetStorage', fn ($q) => $q->where('name', $storage->name))
                // Do not double-count a move that stays on the same shared storage.
                ->where(fn ($q) => $q
                    ->where('server_moves.source_cluster_id', '!=', $node->cluster_id)
                    ->orWhereDoesntHave('sourceStorage', fn ($sq) => $sq->where('name', $storage->name)));
        } else {
            $moves->where('server_moves.target_storage_id', $storage->id)
                ->where(fn ($q) => $q
                    ->whereNull('servers.storage_id')
                    ->orWhere('servers.storage_id', '!=', $storage->id));
        }

        $growth = 0;

        foreach ($this->pendingDiskReservations() as $row) {
            if ($storage->is_shared ? ($row['cluster_id'] === $node->cluster_id && $row['storage_name'] === $storage->name) : $row['storage_id'] === $storage->id) {
                $growth += $row['extra_mib'];
            }
        }

        return (int) $query->sum('disk_mib') + (int) $moves->sum('servers.disk_mib') + $growth;
    }

    /**
     * Incoming disk copies and disk growth of resource changes still queued or running: servers.disk_mib
     * changes only once the disk grew, but the storage is promised already.
     *
     * @return list<array{storage_id: int, cluster_id: int, storage_name: string, extra_mib: int}>
     */
    private function pendingDiskReservations(): array
    {
        $rows = [];

        $copies = Task::query()
            ->where('type', TaskType::MoveDisk)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->with('server:id,storage_id,cluster_id,disk_mib')
            ->get(['id', 'server_id', 'input']);
        $targets = Storage::query()->whereIn('id', $copies->pluck('input.storage_id'))->get(['id', 'name', 'is_shared'])->keyBy('id');
        foreach ($copies as $copy) {
            $storage = $targets->get($copy->input['storage_id'] ?? 0);
            $server = $copy->server;

            if ($storage === null) {
                continue;
            }

            $required = is_numeric($copy->input['required_mib'] ?? null) ? (int) $copy->input['required_mib'] : $server->disk_mib;
            $extra = $server->storage_id === $storage->id && ! ($copy->input['resume'] ?? false) ? max(0, $required - $server->disk_mib) : $required;

            if ($extra > 0) {
                $rows[] = [
                    'storage_id' => $storage->id,
                    'cluster_id' => $server->cluster_id,
                    'storage_name' => $storage->is_shared ? $storage->name : '',
                    'extra_mib' => $extra,
                ];
            }
        }

        foreach (Task::query()
            ->where('type', TaskType::ChangeResources)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->with('server.storage:id,name')
            ->get(['id', 'server_id', 'input']) as $task) {
            $server = $task->server;
            $target = (int) ($task->input['target_disk_mib'] ?? 0);

            if ($server->storage === null || $target <= $server->disk_mib) {
                continue;
            }

            $rows[] = [
                'storage_id' => $server->storage->id,
                'cluster_id' => $server->cluster_id,
                'storage_name' => $server->storage->name,
                'extra_mib' => $target - $server->disk_mib,
            ];
        }

        return $rows;
    }

    /**
     * @return array{count: int, cpu: int, memory_mib: int}
     */
    private function booked(Node $node): array
    {
        $row = Server::query()->occupying()->where('node_id', $node->id)
            ->selectRaw('count(*) as servers, coalesce(sum(cpu_cores), 0) as cpu, coalesce(sum(memory_mib), 0) as memory')
            ->toBase()
            ->first();

        $incoming = ServerMove::query()
            ->where('server_moves.target_node_id', $node->id)
            ->where('server_moves.source_node_id', '!=', $node->id)
            ->whereNull('server_moves.recorded_at')
            ->where(fn ($q) => $q
                ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhereNotNull('server_moves.settling_at')
                ->orWhere(fn ($failed) => $failed
                    ->where('server_moves.status', ServerMoveStatus::Failed)
                    ->whereNotNull('server_moves.migrated_at')))
            ->join('servers', 'servers.id', '=', 'server_moves.server_id')
            ->where('servers.status', '!=', ServerStatus::Terminated)
            ->selectRaw('count(*) as servers, coalesce(sum(servers.cpu_cores), 0) as cpu, coalesce(sum(servers.memory_mib), 0) as memory')
            ->toBase()
            ->first();

        return [
            'count' => (int) ($row->servers ?? 0) + (int) ($incoming->servers ?? 0),
            'cpu' => (int) ($row->cpu ?? 0) + (int) ($incoming->cpu ?? 0),
            'memory_mib' => (int) ($row->memory ?? 0) + (int) ($incoming->memory ?? 0),
        ];
    }

    private function hasBridge(Node $node, string $bridge): bool
    {
        return $node->bridges->contains(fn ($candidate) => $candidate->name === $bridge && $candidate->is_active);
    }

    /**
     * Prefer a template on the node itself (works with local storage); otherwise
     * clone from another node of the cluster (needs shared storage on Proxmox).
     *
     * @param  Collection<int, ProxmoxTemplate>  $templates
     */
    private function pickTemplate(Collection $templates, Node $node): ProxmoxTemplate
    {
        return $templates->firstWhere('node_id', $node->id)
            ?? $this->sharedTemplate($templates, $node)
            ?? $templates->where('cluster_id', $node->cluster_id)->firstOrFail();
    }

    /**
     * A template of $node's cluster on shared storage, which Proxmox clones to $node.
     *
     * @param  Collection<int, ProxmoxTemplate>  $templates
     */
    private function sharedTemplate(Collection $templates, Node $node): ?ProxmoxTemplate
    {
        return $templates->first(fn (ProxmoxTemplate $template) => $template->cluster_id === $node->cluster_id && $template->onSharedStorage());
    }
}
