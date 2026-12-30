<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Backups\BackupJobCollector;
use App\Domain\Errors\OperationErrors;
use App\Domain\Networking\ProtectedAddresses;
use App\Domain\Notifications\AdminNotifier;
use App\Enums\ClusterType;
use App\Enums\NodeStatus;
use App\Enums\NotificationEvent;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\NetworkBridge;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\Storage;
use App\Proxmox\Data\BridgeInfo;
use App\Proxmox\Data\NodeInfo;
use App\Proxmox\Data\StorageInfo;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxAuthenticationFailed;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a cluster's nodes, storages, bridges and VM templates from Proxmox and
 * mirrors them in the database, then the health of its storages and disks
 * (docs/adr/0047). Things that disappeared from Proxmox are marked as
 * unavailable rather than deleted (except templates, which have no state of their own).
 */
final readonly class ClusterSynchronizer
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private ProtectedAddresses $protected,
        private DriftDetector $drift,
        private FirewallChecker $firewall,
        private AdminNotifier $notifier,
        private StorageHealthCollector $health,
        private ContainerArchiveDiscovery $containerArchives,
        private NodeSystemReader $systems,
        private BackupJobCollector $backupJobs,
    ) {}

    /**
     * Longest a sync may hold its cluster's lock: longer than a sync with slow SMART
     * reads, shorter than the 5 minutes between scheduled syncs, so one killed in the
     * middle keeps the next from running only once (like `SyncCluster::$uniqueFor`).
     */
    private const LOCK_SECONDS = 240;

    /** How long a sync waits for another of the same cluster: within `SyncCluster::$timeout`. */
    private const LOCK_WAIT_SECONDS = 90;

    /**
     * Syncs of one cluster run one at a time: the scheduled `infra:sync` and a
     * `SyncCluster` job (saving a cluster, *Sync now*) would otherwise each find the
     * other's new drifts missing and record them twice, and mail about them twice.
     *
     * @return bool false when another sync of the cluster kept running past the wait,
     *              so this one was skipped (that one records the same state)
     *
     * @throws ProxmoxException when Proxmox can't be reached or rejects the request
     */
    public function sync(Cluster $cluster): bool
    {
        $lock = Cache::lock('cluster-sync:'.$cluster->id, self::LOCK_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return false;
        }

        try {
            // Removed from the panel while this sync waited or was queued: it must not bring its nodes back.
            if (! Cluster::query()->whereKey($cluster->id)->exists()) {
                return false;
            }

            $this->syncNow($cluster);
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * @throws ProxmoxException when Proxmox can't be reached or rejects the request
     */
    private function syncNow(Cluster $cluster): void
    {
        $client = $this->clients->forCluster($cluster);

        try {
            $version = $client->version();
            $status = $client->cluster()->status();
            $nodes = $client->nodes()->list();

            // Proxmox always lists at least the node that answers: an empty list is a
            // broken answer, which must not mark every node as gone.
            if ($nodes === []) {
                throw new ProxmoxException('Proxmox listed no nodes.');
            }

            $storages = $client->cluster()->storages();
            $guests = $client->cluster()->guests();
            $bridges = $this->fetchBridges($client, $nodes);
            $firewall = $client->cluster()->firewall();
        } catch (ProxmoxException $e) {
            // Mailed only when it was reachable at the last sync (docs/adr/0044).
            $wasReachable = $cluster->last_synced_at !== null && $cluster->last_sync_error === null;
            $cluster->forceFill(['last_sync_error' => $e->getMessage()])->save();
            app(OperationErrors::class)->clusterUnreachable($cluster, $e);

            if ($wasReachable) {
                $this->notifier->clusterUnreachable($cluster, $e->getMessage());
            }

            throw $e;
        }

        $nodeModels = DB::transaction(function () use ($cluster, $version, $status, $nodes, $storages, $guests, $bridges, $firewall) {
            $cluster->forceFill([
                'type' => $status->isCluster() ? ClusterType::Cluster : ClusterType::Standalone,
                'proxmox_cluster_name' => $status->clusterName,
                'pve_version' => $version !== '' ? $version : null,
                'last_synced_at' => now(),
                'last_sync_error' => null,
                // Without these the VM firewalls stop no spoofing (docs/adr/0033).
                'firewall_enabled' => $firewall->enabled,
                'firewall_ebtables' => $firewall->ebtables,
            ])->save();

            $nodeModels = $this->syncNodes($cluster, $nodes, $status->nodeAddresses);
            $this->syncStorages($nodeModels, $storages);
            $this->syncBridges($nodeModels, $bridges);
            $this->syncTemplates($cluster, $nodeModels, $guests);
            $this->reserveNodeAddresses($cluster);

            return $nodeModels;
        });
        app(OperationErrors::class)->clusterSynced($cluster);
        $this->notifier->recovered(NotificationEvent::ClusterUnreachable, "cluster:{$cluster->id}");

        if ($status->isCluster()) {
            try {
                $snapshot = ClusterHa::read($client->cluster(), $status->quorate, $guests);
                $cluster->forceFill(['ha_snapshot' => $snapshot, 'ha_sync_error' => null])->save();
            } catch (ProxmoxException $e) {
                $permissionError = $e instanceof ProxmoxAuthenticationFailed || $e->getCode() === 403;
                $cluster->forceFill(['ha_sync_error' => $permissionError ? 'permission' : 'unavailable'])->save();
            }
        } elseif ($cluster->ha_snapshot !== null || $cluster->ha_sync_error !== null) {
            $cluster->forceFill(['ha_snapshot' => null, 'ha_sync_error' => null])->save();
        }

        // Outside the transaction: SMART reads can take a few seconds per node. Storage
        // health never fails the sync, also not on answers shaped unlike expected.
        $online = array_values(array_map(fn (NodeInfo $node) => $node->name, array_filter($nodes, fn (NodeInfo $node) => $node->online)));

        // SAN endpoints depend on each node's own pve-manager version.
        try {
            $this->systems->read($client, $nodeModels, $online);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            $this->health->collect($cluster, $client, $nodeModels, $online);
        } catch (Throwable $e) {
            report($e);
        }

        // Backup and replication jobs of Proxmox (docs/adr/0111).
        try {
            $this->backupJobs->collect($cluster, $client, $nodeModels, $online, $guests);
        } catch (Throwable $e) {
            report($e);
        }

        $this->readTemplateDisks($cluster, $client);
        $this->containerArchives->sync($cluster, $client);
        $this->drift->detect($cluster, $guests, $this->firewall->check($cluster, $guests));
    }

    /**
     * @param  list<NodeInfo>  $nodes
     * @return array<string, list<BridgeInfo>>
     */
    private function fetchBridges(ProxmoxClient $client, array $nodes): array
    {
        $bridges = [];

        foreach ($nodes as $node) {
            if (! $node->online) {
                continue;
            }

            // Proxmox proxies this call to the node itself, which can fail while /nodes
            // still says online (e.g. a node being removed). That node keeps its last
            // known bridges instead of failing the sync of the whole cluster.
            try {
                $bridges[$node->name] = $client->nodes()->bridges($node->name);
            } catch (ProxmoxException $e) {
                Log::warning('Could not read the bridges of a Proxmox node.', ['node' => $node->name, 'error' => $e->getMessage()]);
            }
        }

        return $bridges;
    }

    /**
     * @param  list<NodeInfo>  $nodes
     * @param  array<string, string>  $addresses  per node name: its address in the cluster (ClusterStatus)
     * @return array<string, Node> keyed by node name
     */
    private function syncNodes(Cluster $cluster, array $nodes, array $addresses = []): array
    {
        $models = [];
        $removed = array_flip($cluster->nodes()->onlyTrashed()->pluck('name')->all());

        foreach ($nodes as $info) {
            // Offline nodes don't report resources: keep the last known values.
            $values = array_filter([
                'cpu_cores' => $info->cpuCores,
                'memory_bytes' => $info->memoryBytes,
                'last_seen_at' => $info->online ? now() : null,
                // Where a server moved in from another cluster is sent to (docs/adr/0037 §5).
                'address' => $addresses[$info->name] ?? null,
            ], fn ($value) => $value !== null);

            // A node an administrator removed from the panel comes back once Proxmox reports
            // it online again, e.g. after it rejoined the cluster (docs/adr/0057). A dead one
            // stays in Proxmox's list until `pvecm delnode`, and stays removed here.
            if (! $info->online && isset($removed[$info->name])) {
                continue;
            }

            $models[$info->name] = $this->upsert($cluster->nodes()->withTrashed(), ['name' => $info->name], [
                'status' => $info->online ? NodeStatus::Online : NodeStatus::Offline,
                'deleted_at' => null,
                ...$values,
            ], newOnly: array_filter([
                // A new node starts with the cluster's over-commit (a cluster not
                // read back since it was created has none loaded: the columns' defaults; never zero).
                'cpu_overcommit' => $cluster->cpu_overcommit,
                'memory_overcommit' => $cluster->memory_overcommit,
                'disk_overcommit' => $cluster->disk_overcommit,
            ]));
        }

        // Nodes Proxmox no longer reports (removed from the cluster, renamed…): kept, so
        // their servers still have a node, until an administrator removes them. Their
        // storages and bridges are gone with them.
        $missing = $cluster->nodes()->whereNotIn('name', array_keys($models))->pluck('id');

        if ($missing->isNotEmpty()) {
            Node::query()->whereKey($missing)->update(['status' => NodeStatus::Unknown]);
            Storage::query()->whereIn('node_id', $missing)->update(['is_available' => false]);
            NetworkBridge::query()->whereIn('node_id', $missing)->update(['is_active' => false]);
        }

        return $models;
    }

    /**
     * @param  array<string, Node>  $nodes
     * @param  list<StorageInfo>  $storages
     */
    private function syncStorages(array $nodes, array $storages): void
    {
        $seen = [];

        foreach ($storages as $info) {
            $node = $nodes[$info->node] ?? null;

            if ($node === null) {
                continue;
            }

            $this->upsert($node->storages(), ['name' => $info->name], [
                'type' => $info->type,
                'content' => $info->content,
                'is_shared' => $info->shared,
                'is_available' => $info->available,
                // A storage a node cannot read is listed with 0 bytes: it keeps its last known size.
                ...($info->available || ($info->totalBytes ?? 0) > 0
                    ? ['total_bytes' => $info->totalBytes, 'used_bytes' => $info->usedBytes]
                    : []),
            ]);

            $seen[$node->id][] = $info->name;
        }

        foreach ($nodes as $node) {
            $node->storages()
                ->whereNotIn('name', $seen[$node->id] ?? [])
                ->update(['is_available' => false]);
        }
    }

    /**
     * @param  array<string, Node>  $nodes
     * @param  array<string, list<BridgeInfo>>  $bridges
     */
    private function syncBridges(array $nodes, array $bridges): void
    {
        foreach ($bridges as $nodeName => $nodeBridges) {
            $node = $nodes[$nodeName] ?? null;

            if ($node === null) {
                continue;
            }

            $node->forceFill(['bridges_read_at' => now()])->save();

            foreach ($nodeBridges as $info) {
                $this->upsert($node->bridges(), ['name' => $info->name], [
                    'is_active' => $info->active,
                    'is_vlan_aware' => $info->vlanAware,
                    'cidr' => $info->cidr,
                    'comments' => $info->comments,
                ]);
            }

            $node->bridges()
                ->whereNotIn('name', array_map(fn ($bridge) => $bridge->name, $nodeBridges))
                ->update(['is_active' => false]);
        }
    }

    /**
     * @param  array<string, Node>  $nodes
     * @param  list<VmResource>  $guests
     */
    private function syncTemplates(Cluster $cluster, array $nodes, array $guests): void
    {
        $vmids = [];

        foreach ($guests as $guest) {
            $node = $nodes[$guest->node] ?? null;

            if (! $guest->template || $guest->type !== 'qemu' || $node === null) {
                continue;
            }

            $template = $this->upsert($cluster->proxmoxTemplates(), ['vmid' => $guest->vmid], [
                'node_id' => $node->id,
                'name' => $guest->name,
            ]);

            // Read again (readTemplateDisks()) once it moved to another node.
            if ($template->wasChanged('node_id')) {
                $template->forceFill(['disk_storages' => null])->save();
            }

            $vmids[] = $guest->vmid;
        }

        // Deleting a template takes the OS templates' links to it with it. An
        // answer that lists no guest at all is not trusted for that (a cluster
        // whose VMs are all gone keeps its templates until one is listed again).
        if ($guests !== []) {
            $cluster->proxmoxTemplates()->whereNotIn('vmid', $vmids)->delete();
        }
    }

    /**
     * Where the disks of templates not read yet are (docs/adr/0058), from
     * their configuration: once per template, outside the transaction. A
     * failure leaves them unknown; copies are still checked when they start.
     */
    private function readTemplateDisks(Cluster $cluster, ProxmoxClient $client): void
    {
        $templates = $cluster->proxmoxTemplates()->whereNull('disk_storages')->with('node:id,name')->get();

        foreach ($templates as $template) {
            try {
                $config = $client->qemu($template->node->name)->config($template->vmid);
            } catch (Throwable $e) {
                Log::warning('Could not read the configuration of a template.', ['vmid' => $template->vmid, 'error' => $e->getMessage()]);

                continue;
            }

            if ($config !== null) {
                $template->forceFill(['disk_storages' => ProxmoxTemplate::diskStoragesOf($config)])->save();
            }
        }
    }

    /**
     * A node's own IP must never be given to a server: reserve it in any pool
     * that contains it (unless an admin already assigned it to a server).
     */
    private function reserveNodeAddresses(Cluster $cluster): void
    {
        $addresses = $this->protected->nodeAddresses($cluster->location_id);

        if ($addresses === []) {
            return;
        }

        IpAddress::query()
            ->whereIn('address', $addresses)
            // Only the location's pools: another location may use the same private range.
            ->whereHas('pool', fn ($query) => $query->where('location_id', $cluster->location_id))
            ->whereNull('server_id')
            ->whereNull('server_move_id')
            ->where('is_reserved', false)
            ->update(['is_reserved' => true, 'notes' => 'Proxmox node']);
    }

    /**
     * updateOrCreate() without mass-assignment protection: these columns are
     * owned by the sync and deliberately not fillable from requests.
     *
     * @template TModel of Model
     * @template TParent of Model
     *
     * @param  HasMany<TModel, TParent>  $relation
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $newOnly  written only when the row is created
     * @return TModel
     */
    private function upsert(HasMany $relation, array $keys, array $values, array $newOnly = []): Model
    {
        $model = (clone $relation->getQuery())->where($keys)->first();
        $model = $model ?? $relation->make()->forceFill($newOnly);
        $model->forceFill([...$keys, ...$values])->save();

        return $model;
    }
}
