<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Domain\Apps\AppInstallations;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\SuspendMode;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\NetworkBridge;
use App\Models\PlacementGroup;
use App\Models\ProxmoxTemplate;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use App\Provisioning\IpAllocator;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Pipelines\MoveDiskPipeline;
use App\Provisioning\Placement\MovePlacement;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\Placement\PlacementRules;
use App\Provisioning\ServerSpec;
use App\Provisioning\TaskRunner;
use App\Provisioning\VmidAllocator;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Moves a server to another node, cluster or location (docs/adr/0037):
 * checks that it can go there, reserves the target VMID and, for another
 * location, the new addresses under the provisioning lock of the locations
 * involved, and queues the move task. Administrators only.
 */
final readonly class ServerMover
{
    /** How long a move request may hold its locations' locks. */
    private const int LOCK_SECONDS = 120;

    public function __construct(
        private NodePlacer $placer,
        private IpAllocator $ips,
        private VmidAllocator $vmids,
        private ProxmoxClientFactory $clients,
        private TaskRunner $tasks,
    ) {}

    /**
     * Whether moves to other clusters are turned on (Panel settings, docs/adr/0038).
     */
    public static function crossClusterEnabled(): bool
    {
        return (bool) PanelSettings::get('cross_cluster_moves');
    }

    /**
     * Why the server cannot move into this cluster, or null. Its own cluster always takes it.
     */
    public static function clusterRefusal(Server $server, Cluster $cluster): ?string
    {
        if ($cluster->id === $server->cluster_id) {
            return null;
        }

        if (! self::crossClusterEnabled()) {
            return 'Moving servers to another cluster is turned off (Panel settings).';
        }

        if (! $cluster->receivesMoves()) {
            return 'The target cluster has no incoming move token, so servers cannot be moved into it.';
        }

        return null;
    }

    /**
     * Why the server cannot be moved right now, or null. Lists of servers pass
     * what they read of all of them at once.
     */
    public static function serverRefusal(Server $server, ?OpenWork $work = null): ?string
    {
        // Containers have no QEMU configuration to migrate; the mover would only
        // report their VM missing from its node (PVE 9.3.1, 2026-12-17).
        if ($server->guest_type === GuestType::Lxc) {
            return 'Only KVM servers can be moved.';
        }

        if (! in_array($server->status, [ServerStatus::Active, ServerStatus::Suspended], true)) {
            return 'A server can only be moved while it is active or suspended.';
        }

        // Proxmox would carry the paused memory over, or start it on the target (docs/adr/0058).
        if ($server->status === ServerStatus::Suspended && $server->suspend_mode === SuspendMode::Pause) {
            return 'The server is suspended paused: unsuspend it before moving it.';
        }

        if ($work?->hasTask($server) ?? $server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
            return 'Another task is still running for this server.';
        }

        return ($work?->hasScript($server) ?? AppInstallations::scriptRunning($server)) ? 'An app script is running on this server: wait until it has finished.' : null;
    }

    /**
     * Whether some of the server's addresses are routed to its node by the
     * provider (routed pools): the move needs the administrator to confirm
     * that they follow it (docs/adr/0037 §2).
     */
    public static function hasRoutedAddresses(Server $server): bool
    {
        return $server->ipAddresses()->whereHas('pool', fn ($query) => $query->where('network_model', NetworkModel::Routed))->exists();
    }

    /**
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    public function request(Server $server, MoveTarget $target, User $actor, ?string $ipAddress): ServerMove
    {
        if ($server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
            throw new TaskAlreadyRunning;
        }

        if (($refusal = self::serverRefusal($server)) !== null) {
            throw new ProvisioningException($refusal);
        }

        if ($server->network_model === NetworkModel::Nat) {
            throw ProvisioningException::unsupportedNetworkModel();
        }

        if (self::hasRoutedAddresses($server) && ! $target->routedConfirmed) {
            throw new ProvisioningException('Confirm that the provider routes the addresses of this server to the new node.');
        }

        $location = $this->targetLocation($target);
        $sameLocation = $location->id === $server->location_id;
        $groups = $target->group === null ? null : new Collection([$target->group->load(['nodes', 'storages'])]);

        $this->checkVm($server);

        // Both locations' locks, always in the same order: the target's addresses and VMIDs are reserved.
        $locks = array_values(array_unique([$server->location_id, $location->id]));
        sort($locks);

        [$move, $task] = $this->locked($locks, function () use ($server, $target, $groups, $location, $sameLocation, $actor, $ipAddress) {
            $server->refresh();

            if (($refusal = self::serverRefusal($server)) !== null) {
                throw new ProvisioningException($refusal);
            }

            $spec = $this->spec($server);
            [$ipv4Pool, $ipv6Pool] = $sameLocation ? [null, null] : $this->targetPools($server, $location, $spec, $target->ipv4Pool);
            $targetPool = $ipv4Pool ?? $ipv6Pool;
            $bridge = $sameLocation ? $this->currentBridge($server) : ($targetPool === null ? 'vmbr0' : $targetPool->bridge);

            $placement = $this->placer->placeMove(
                $server,
                $spec,
                $bridge,
                new PlacementRules(groups: $groups, node: $target->node, storage: $target->storage, bridges: $sameLocation ? array_values(array_unique(array_column((new NetworkCards)->cards($server), 'bridge'))) : ($ipv6Pool === null ? [] : [$ipv6Pool->bridge])),
                fn (Cluster $cluster) => self::clusterRefusal($server, $cluster),
            );
            if ($sameLocation) {
                foreach ((new NetworkCards)->cards($server) as $card) {
                    if (! $placement->node->bridges()->where('name', $card['bridge'])->where('is_active', true)->exists()) {
                        throw new ProvisioningException('The chosen node does not have the bridge :bridge.', ['bridge' => $card['bridge']]);
                    }

                    // Such a card names its VLANs, which only a VLAN-aware bridge takes: Proxmox would fail in the middle of the move.
                    if ($card['vlan_tag'] === null && NetworkBridge::needsClosedTrunk($server->node_id, $card['bridge'])
                        && ! NetworkBridge::needsClosedTrunk($placement->node->id, $card['bridge'])) {
                        throw new ProvisioningException('The bridge :bridge is VLAN aware on the current node but not on the chosen one. Make both the same in Proxmox first.', ['bridge' => $card['bridge']]);
                    }
                }
            }
            $kind = match (true) {
                $placement->node->cluster_id === $server->cluster_id => ServerMoveKind::Node,
                $sameLocation => ServerMoveKind::Cluster,
                default => ServerMoveKind::Location,
            };

            if ($kind->crossesClusters() && $placement->node->apiHost() === null) {
                throw new ProvisioningException('The address of the target node is not known yet: sync its cluster, or set its API address on the node.');
            }

            if ($kind === ServerMoveKind::Node) {
                $this->checkMigration($server, $placement);
            }

            $this->checkImageFormats($server, $placement, $kind);

            $vmid = $kind === ServerMoveKind::Node ? $server->vmid : $this->vmids->firstFree($placement->node->cluster, preferred: $server->vmid);

            return DB::transaction(function () use ($server, $placement, $kind, $vmid, $location, $ipv4Pool, $ipv6Pool, $spec, $actor, $ipAddress) {
                if ($kind->crossesClusters()) {
                    $this->vmids->assertAvailableForReservation($placement->node->cluster, $vmid);
                }

                $move = $this->insertMove($server, $placement, $kind, $vmid, $location, $actor);

                if ($kind === ServerMoveKind::Location) {
                    $this->ips->assign($move, $ipv4Pool, $spec->ipv4Count, $ipv6Pool, $spec->ipv6Count);
                }

                $task = $this->tasks->start($server, TaskType::Move, $actor, allowedFrom: [ServerStatus::Active, ServerStatus::Suspended], dispatch: false, guard: function (Server $current): void {
                    // Under the server's lock: an app script started, a paused suspension or
                    // another move since the checks above would be carried into this one.
                    if (($refusal = self::serverRefusal($current)) !== null) {
                        throw new ProvisioningException($refusal);
                    }

                    // TaskRunner lets moves past an unfinished move (a move finishes one);
                    // a new move must not start from where the VM no longer is.
                    if (ServerMove::query()->where('server_id', $current->id)->whereNotNull('migrated_at')->whereNull('recorded_at')->exists()) {
                        throw new ProvisioningException('The server was moved but the move is not finished. Finish the move first.');
                    }
                });
                // Dispatched after the commit: tasks:redispatch publishes it again if that is lost.
                $task->forceFill(['server_move_id' => $move->id, 'dispatch_due_at' => now()])->save();

                AuditLog::record('server.move_started', $actor, $server, $this->auditProperties($move), $ipAddress);

                return [$move, $task];
            });
        });

        RunServerTask::dispatch($task);

        return $move;
    }

    /**
     * Run the steps of a move again whose VM Proxmox already moved, after a
     * later step failed (docs/adr/0037 §7).
     *
     * @throws ProvisioningException
     */
    public function finish(ServerMove $move, User $actor, ?string $ipAddress): void
    {
        $server = $move->server;

        if (! $move->canFinish() || $server->moves()->first()?->isNot($move)) {
            throw new ProvisioningException('This move cannot be finished again.');
        }

        if ($server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
            throw new TaskAlreadyRunning;
        }

        DB::transaction(function () use ($server, $move, $actor, $ipAddress) {
            // Match the server-before-move lock order used by TaskFailer::failMove().
            $lockedServer = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
            $lockedMove = ServerMove::query()->whereKey($move->id)->lockForUpdate()->firstOrFail();

            if (! $lockedMove->canFinish() || $lockedServer->moves()->first()?->isNot($lockedMove)) {
                throw new ProvisioningException('This move cannot be finished again.');
            }

            $lockedMove->forceFill(['status' => ServerMoveStatus::Queued, 'error' => null, 'finished_at' => null])->save();
            $task = $this->tasks->start($lockedServer, TaskType::Move, $actor, allowedFrom: [ServerStatus::Active, ServerStatus::Suspended]);
            $task->forceFill(['server_move_id' => $lockedMove->id])->save();

            AuditLog::record('server.move_resumed', $actor, $lockedServer, $this->auditProperties($lockedMove), $ipAddress);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function auditProperties(ServerMove $move): array
    {
        $move->loadMissing(['sourceCluster', 'sourceNode', 'targetCluster', 'targetNode', 'reservedAddresses']);

        return [
            'hostname' => $move->server->hostname,
            'kind' => $move->kind->value,
            'from' => ['cluster' => $move->sourceCluster->name, 'node' => $move->sourceNode->name, 'vmid' => $move->source_vmid],
            'to' => ['cluster' => $move->targetCluster->name, 'node' => $move->targetNode->name, 'vmid' => $move->target_vmid],
            'new_addresses' => $move->reservedAddresses->pluck('address')->all(),
        ];
    }

    /**
     * @throws ProvisioningException
     */
    private function targetLocation(MoveTarget $target): Location
    {
        if ($target->node !== null) {
            return $target->node->cluster->location;
        }

        if ($target->group instanceof PlacementGroup) {
            return $target->group->location;
        }

        throw new ProvisioningException('Choose a node or a placement group.');
    }

    private function spec(Server $server): ServerSpec
    {
        $counts = $server->ipAddresses()->with('pool')->get()->countBy(fn (IpAddress $address) => $address->pool->version->value);

        return new ServerSpec(
            cpuCores: $server->cpu_cores,
            memoryMib: $server->memory_mib,
            diskMib: $server->disk_mib,
            ipv4Count: (int) ($counts[IpVersion::V4->value] ?? 0),
            ipv6Count: (int) ($counts[IpVersion::V6->value] ?? 0),
        );
    }

    /**
     * The bridge of the server's primary address, which its net0 is on.
     */
    private function currentBridge(Server $server): string
    {
        return $server->ipAddresses()->with('pool')->first()?->pool->bridge ?? 'vmbr0';
    }

    /**
     * The pools of the target location the new addresses come from: as many
     * of each version as the server has, IPv6 on the IPv4 pool's bridge and
     * VLAN (one net0). A server never loses a version of its addresses.
     *
     * @return array{IpPool|null, IpPool|null}
     *
     * @throws ProvisioningException
     */
    private function targetPools(Server $server, Location $location, ServerSpec $spec, ?IpPool $chosen): array
    {
        if ($chosen !== null && ! $this->ips->usableIpv4Pool($chosen, $location, $server->network_model)) {
            throw new ProvisioningException('The IPv4 pool :pool is not an active pool of this location for the chosen network model.', ['pool' => $chosen->name]);
        }

        $ipv4Pool = $spec->ipv4Count === 0 ? null : ($chosen ?? $this->ips->ipv4Pool($location, $server->network_model, $spec->ipv4Count));

        if ($ipv4Pool !== null && $this->ips->freeIpv4Count($ipv4Pool) < $spec->ipv4Count) {
            throw ProvisioningException::noAddresses('IPv4');
        }

        $ipv6Pool = null;

        if ($spec->ipv6Count > 0) {
            $ipv6Pool = $this->ips->sameNetworkPools($location, $server->network_model, IpVersion::V6, $ipv4Pool)->first()
                ?? $this->ips->ipv6Pool($location, $server->network_model, $spec->ipv6Count)
                ?? throw ProvisioningException::noAddresses('IPv6');
        }

        return [$ipv4Pool, $ipv6Pool];
    }

    /**
     * What Proxmox's configuration says against a move: the VM must exist
     * on its node and have no snapshots (docs/adr/0037 §2).
     *
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    private function checkVm(Server $server): void
    {
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        $config = $qemu->config($server->vmid)
            ?? throw new ProvisioningException('The VM of this server is not on its node.');

        if (isset($config['parent'])) {
            throw new ProvisioningException('The VM has snapshots: delete them before moving the server.');
        }

        // Proxmox hands a migration of an HA-managed VM to the HA manager: the task ends at once,
        // the VM moves later on its own and the chosen storage is ignored (PVE 9.3.1, 2026-12-07).
        if ($qemu->status($server->vmid)['ha_managed']) {
            throw new ProvisioningException('Proxmox HA manages this VM and would move it on its own, ignoring the chosen storage: remove it from HA before moving the server.');
        }
    }

    /**
     * Within a cluster: Proxmox's own preconditions, and no linked clone on
     * local storage, whose base image is only on its node (docs/adr/0037 §2).
     *
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    private function checkMigration(Server $server, MovePlacement $placement): void
    {
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        $config = $qemu->config($server->vmid) ?? [];
        foreach (MoveDiskPipeline::volumes($config) as $volume) {
            if (preg_match('#^([^:]+):(?:\d+/)?base-\d+-disk-\d+(?:\.[^/,]+)?/#', $volume, $match) !== 1) {
                continue;
            }

            $shared = $server->node->storages()->where('name', $match[1])->where('is_shared', true)->exists();

            if (! $shared) {
                throw new ProvisioningException('The server is a linked clone on local storage and cannot be moved to another node yet.');
            }
        }

        // The migration copies the disks to the target storage unless they stay on shared storage (MoveServerPipeline).
        $disksMapped = ! ($placement->storage->is_shared && $placement->storage->name === $server->storage?->name);
        $refusal = $qemu->migrationPreconditions($server->vmid, $placement->node->name)->refusal($placement->node->name, $disksMapped);

        if ($refusal !== null) {
            throw new ProvisioningException(...$refusal);
        }
    }

    /**
     * A disk image Proxmox cannot copy offline to the target storage: a
     * qcow2 image goes only to file storages unless the running server is
     * moved live, which converts it (Storage::takesImagesOffline()). Moves to
     * another location are offline. Disks that stay on shared storage are
     * not copied.
     *
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    private function checkImageFormats(Server $server, MovePlacement $placement, ServerMoveKind $kind): void
    {
        if ($kind === ServerMoveKind::Node && $placement->storage->is_shared && $placement->storage->name === $server->storage?->name) {
            return;
        }

        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        $formats = ProxmoxTemplate::imageFormatsOf($qemu->config($server->vmid) ?? []);

        if ($placement->storage->takesImagesOffline($formats)) {
            return;
        }

        if ($kind !== ServerMoveKind::Location && $qemu->status($server->vmid)['status'] === 'running') {
            return;
        }

        throw new ProvisioningException('The server has a :format disk image, which Proxmox copies offline only to file storages: choose a file storage, or move the running server within its location so its disks are copied live.', [
            'format' => implode(', ', array_diff($formats, ['raw'])),
        ]);
    }

    private function insertMove(Server $server, MovePlacement $placement, ServerMoveKind $kind, int $vmid, Location $location, User $actor): ServerMove
    {
        $move = new ServerMove;
        $move->forceFill([
            'server_id' => $server->id,
            'user_id' => $actor->id,
            'kind' => $kind,
            'status' => ServerMoveStatus::Queued,
            'source_location_id' => $server->location_id,
            'source_cluster_id' => $server->cluster_id,
            'source_node_id' => $server->node_id,
            'source_storage_id' => $server->storage_id,
            'source_vmid' => $server->vmid,
            'target_location_id' => $location->id,
            'target_cluster_id' => $placement->node->cluster_id,
            'target_node_id' => $placement->node->id,
            'target_storage_id' => $placement->storage->id,
            'target_vmid' => $vmid,
        ])->save();

        return $move;
    }

    /**
     * Run $work under the provisioning locks of these locations.
     *
     * @template T
     *
     * @param  list<int>  $locations  ascending
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(array $locations, callable $work): mixed
    {
        $location = array_shift($locations);

        if ($location === null) {
            return $work();
        }

        // Longer than other provisioning: the checks ask Proxmox (migration preconditions, image
        // formats), and a lock that expired meanwhile would let another request reserve the same VMID.
        return Cache::lock("provisioning:location:{$location}", self::LOCK_SECONDS)->block(15, fn () => $this->locked($locations, $work));
    }
}
