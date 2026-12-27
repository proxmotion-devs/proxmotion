<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Overview;
use App\Domain\Infrastructure\ClusterRemover;
use App\Domain\Infrastructure\NodeNotRemovable;
use App\Domain\Infrastructure\PermissionChecker;
use App\Domain\Notes\InternalNotes;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClusterRequest;
use App\Http\Requests\Admin\IncomingMovesRequest;
use App\Http\Requests\Admin\OvercommitRequest;
use App\Jobs\SyncCluster;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\NetworkBridge;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\ProxmoxTemplate;
use App\Models\Storage;
use App\Models\TemplateCopy;
use App\Models\User;
use App\Provisioning\Placement\NodePlacer;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\Exceptions\ProxmoxTlsVerificationFailed;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\ProxmoxConnection;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ClusterController extends Controller
{
    public function __construct(private readonly ProxmoxClientFactory $clients) {}

    public function index(): Response
    {
        return Inertia::render('admin/clusters/Index', [
            'clusters' => Cluster::query()->inScope()
                ->with('location:id,uuid,name')
                ->withCount(['nodes', ...Cluster::storageHealthCounts()])
                ->orderBy('name')
                ->get()
                ->map(fn (Cluster $cluster) => $this->clusterProps($cluster)),
            'removedNodes' => $this->removedNodes(),
            'locations' => $this->locationOptions(),
        ]);
    }

    public function store(ClusterRequest $request): RedirectResponse
    {
        $data = $request->clusterData();
        $this->assertConnectionWorks($data);

        $cluster = Cluster::create($data);
        AuditLog::record('cluster.created', $request->user(), $cluster, self::auditedConnection($cluster), $request->ip());
        SyncCluster::dispatch($cluster);

        $this->toast('success', 'Cluster added. Syncing nodes from Proxmox…');

        return to_route('admin.clusters.show', $cluster);
    }

    public function show(Request $request, Cluster $cluster, NodePlacer $placer): Response
    {
        // The nodes' live figures and their history (docs/adr/0059 §6).
        $range = in_array($request->query('range'), Overview::RANGES, true) ? (string) $request->query('range') : 'hour';
        $overview = Overview::for(clusterId: $cluster->id);

        $cluster->load([
            'location:id,uuid,name',
            'nodes' => fn ($query) => $query->orderBy('name'),
            'nodes.storages' => fn ($query) => $query->orderBy('name'),
            'nodes.disks' => fn ($query) => $query->orderBy('devpath'),
            'nodes.bridges' => fn ($query) => $query->orderBy('name'),
            'proxmoxTemplates' => fn ($query) => $query->with('node:id,uuid,name')->orderBy('vmid'),
        ]);

        $capacities = $placer->preloadNodeCapacities($cluster->nodes);
        $storageFree = $placer->preloadStorageFreeMib($cluster->nodes);

        return Inertia::render('admin/clusters/Show', [
            'cluster' => $this->clusterProps($cluster),
            'notes' => fn () => InternalNotes::describe($cluster),
            'ha' => $cluster->ha_snapshot,
            'haSyncError' => $cluster->ha_sync_error,
            'range' => $range,
            'refreshSeconds' => max(15, min(30, (int) PanelSettings::get('dashboard_refresh_seconds'))),
            'live' => fn () => $overview->live(),
            'history' => fn () => $overview->history($range),
            'thresholds' => Overview::thresholds(),
            'storageThresholds' => [
                'warning' => (int) PanelSettings::get('storage_warning_percent'),
                'critical' => (int) PanelSettings::get('storage_critical_percent'),
            ],
            // Where disk temperatures turn amber and red (docs/adr/0059 §2).
            'diskTemperature' => [
                'warning' => (int) PanelSettings::get('disk_temperature_warning'),
                'critical' => (int) PanelSettings::get('disk_temperature_critical'),
            ],
            'locations' => $this->locationOptions(),
            'nodes' => $cluster->nodes->map(fn (Node $node) => [
                'uuid' => $node->uuid,
                'name' => $node->name,
                'status' => $node->status,
                'is_maintenance' => $node->is_maintenance,
                'cpu_cores' => $node->cpu_cores,
                'memory_bytes' => $node->memory_bytes,
                'cpu_overcommit' => (float) $node->cpu_overcommit,
                'memory_overcommit' => (float) $node->memory_overcommit,
                'disk_overcommit' => (float) $node->disk_overcommit,
                // What placement counts as booked now, for the over-commit preview.
                'booked' => self::booked($node, $capacities[$node->id] ?? null),
                'max_servers' => $node->max_servers,
                'lxc_provisioning_enabled' => $node->lxc_provisioning_enabled,
                'address' => $node->address,
                'api_host' => $node->api_host,
                'last_seen_at' => $node->last_seen_at?->toIso8601String(),
                'storages' => $node->storages->map(fn (Storage $storage) => [
                    'id' => $storage->id,
                    'name' => $storage->name,
                    'type' => $storage->type,
                    'content' => $storage->content,
                    'is_shared' => $storage->is_shared,
                    'is_available' => $storage->is_available,
                    'use_for_servers' => $storage->use_for_servers,
                    'use_for_backups' => $storage->use_for_backups,
                    'reader' => $storage->reader,
                    'manage_reader' => request()->user()?->hasPermission(Permission::StoragesManage),
                    'supports_vm_disks' => $storage->supportsVmDisks(),
                    'supports_backups' => $storage->supportsBackups(),
                    'total_bytes' => $storage->total_bytes,
                    'used_bytes' => $storage->used_bytes,
                    // Storage health (docs/adr/0047).
                    'health' => $storage->health,
                    'health_problems' => $storage->health_problems ?? [],
                    'pool_state' => $storage->pool_state,
                    'metadata_used_bytes' => $storage->metadata_used_bytes,
                    'metadata_total_bytes' => $storage->metadata_total_bytes,
                    // Disks booked on it, as placement counts them (over-commit preview).
                    'booked_mib' => $storage->total_bytes === null || ! array_key_exists($storage->id, $storageFree)
                        ? null
                        : (int) round(intdiv($storage->total_bytes, 1024 ** 2) * (float) $node->disk_overcommit - $storageFree[$storage->id]),
                ]),
                'disks' => $node->disks->map(fn (NodeDisk $disk) => [
                    'id' => $disk->id,
                    'devpath' => $disk->devpath,
                    'model' => $disk->model,
                    'serial' => $disk->serial,
                    'type' => $disk->type,
                    'size_bytes' => $disk->size_bytes,
                    'used' => $disk->used,
                    'smart' => $disk->smart,
                    'wearout' => $disk->wearout,
                    'temperature_celsius' => $disk->temperature_celsius,
                    'health' => $disk->health,
                    'health_problems' => $disk->health_problems ?? [],
                    'is_present' => $disk->is_present,
                ]),
                'disk_health_error' => $node->disk_health_error,
                'bridges' => $node->bridges->map(fn (NetworkBridge $bridge) => [
                    'name' => $bridge->name,
                    'is_active' => $bridge->is_active,
                    'is_vlan_aware' => $bridge->is_vlan_aware,
                    'cidr' => $bridge->cidr,
                    'comments' => $bridge->comments,
                ]),
            ]),
            'templates' => $cluster->proxmoxTemplates->map(fn ($template) => [
                'id' => $template->id,
                'vmid' => $template->vmid,
                'name' => $template->name,
                'node' => $template->node->name,
                'node_uuid' => $template->node->uuid,
                // "<node uuid>/<storage>": local storages a copy may go to (docs/adr/0058).
                'copy_storages' => $this->copyStorages($cluster, $template),
            ]),
            // Copies of templates to other nodes, the latest first.
            'templateCopies' => TemplateCopy::query()->inScope()
                ->where('cluster_id', $cluster->id)
                ->with(['sourceNode:id,name', 'targetNode:id,name'])
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (TemplateCopy $copy) => [
                    'uuid' => $copy->uuid,
                    'name' => $copy->name,
                    'source_vmid' => $copy->source_vmid,
                    'vmid' => $copy->vmid,
                    'from' => $copy->sourceNode->name,
                    'to' => $copy->targetNode->name,
                    'storage' => $copy->target_storage,
                    'status' => $copy->status->value,
                    'stage' => $copy->stage,
                    'error' => $copy->error,
                    'created_at' => $copy->created_at?->toIso8601String(),
                    'finished_at' => $copy->finished_at?->toIso8601String(),
                ]),
            'permissionCheck' => session('permission_check'),
            'incomingPermissionCheck' => session('incoming_permission_check'),
        ]);
    }

    /**
     * Ask Proxmox which privileges the token has and show what's missing.
     */
    public function checkPermissions(Cluster $cluster, PermissionChecker $checker): RedirectResponse
    {
        try {
            $results = $checker->check($cluster);
        } catch (ProxmoxException $e) {
            $this->toast('error', 'Could not connect to Proxmox: :error', ['error' => $e->getMessage()]);

            return back();
        }

        return back()->with('permission_check', $results);
    }

    /**
     * The same for the incoming move token (docs/adr/0037 §5).
     */
    public function checkIncomingPermissions(Cluster $cluster, PermissionChecker $checker): RedirectResponse
    {
        try {
            $results = $checker->checkIncoming($cluster);
        } catch (ProxmoxException $e) {
            $this->toast('error', 'Could not connect to Proxmox: :error', ['error' => $e->getMessage()]);

            return back();
        }

        return back()->with('incoming_permission_check', $results);
    }

    /**
     * Save, replace or remove the token servers from other clusters are moved
     * in with, and the certificate fingerprint they connect with
     * (docs/adr/0037 §5). A new token must reach Proxmox.
     */
    public function updateIncoming(IncomingMovesRequest $request, Cluster $cluster): RedirectResponse
    {
        $tokenId = $request->string('incoming_token_id')->trim()->toString();
        $secret = $request->string('incoming_token_secret')->trim()->toString();
        $fingerprint = $request->string('tls_fingerprint')->trim()->upper()->toString();

        if ($tokenId === '') {
            $cluster->forceFill(['incoming_token_id' => null, 'incoming_token_secret' => null, 'tls_fingerprint' => $fingerprint === '' ? null : $fingerprint])->save();
            AuditLog::record('cluster.incoming_token_removed', $request->user(), $cluster, ['cluster' => $cluster->name], $request->ip());
            $this->toast('success', 'Servers can no longer be moved into this cluster.');

            return back();
        }

        $secret = $secret !== '' ? $secret : (string) $cluster->incoming_token_secret;

        if ($secret === '') {
            throw ValidationException::withMessages(['incoming_token_secret' => __('Enter the secret of the token.')]);
        }

        $this->assertConnectionWorks([
            'hosts' => $cluster->hosts,
            'port' => $cluster->port,
            'token_id' => $tokenId,
            'token_secret' => $secret,
            'verify_tls' => $cluster->verify_tls,
        ], tokenField: 'incoming_token_id', hostField: 'incoming_token_id');

        $cluster->forceFill([
            'incoming_token_id' => $tokenId,
            'incoming_token_secret' => $secret,
            'tls_fingerprint' => $fingerprint === '' ? null : $fingerprint,
        ])->save();
        AuditLog::record('cluster.incoming_token_saved', $request->user(), $cluster, ['cluster' => $cluster->name, 'token_id' => $tokenId], $request->ip());

        $this->toast('success', 'Incoming move token saved.');

        return back();
    }

    /**
     * The over-commit of the cluster's new nodes and, when asked, of its nodes now.
     */
    public function updateOvercommit(OvercommitRequest $request, Cluster $cluster): RedirectResponse
    {
        $ratios = array_map(fn (mixed $value) => round((float) $value, 2), $request->safe()->only(['cpu_overcommit', 'memory_overcommit', 'disk_overcommit']));
        $applied = $request->boolean('apply_to_nodes');

        DB::transaction(function () use ($cluster, $ratios, $applied) {
            $cluster->forceFill($ratios)->save();

            if ($applied) {
                $cluster->nodes()->update($ratios);
            }
        });

        AuditLog::record('cluster.overcommit_changed', $request->user(), $cluster, ['cluster' => $cluster->name, ...$ratios, 'applied_to_nodes' => $applied], $request->ip());
        $this->toast('success', $applied ? 'Over-commit saved and set on every node of the cluster.' : 'Over-commit saved for new nodes.');

        return back();
    }

    public function update(ClusterRequest $request, Cluster $cluster): RedirectResponse
    {
        $data = $request->clusterData();
        $this->assertConnectionWorks([...$data, 'token_secret' => $data['token_secret'] ?? $cluster->token_secret]);

        $source = $cluster->location_id;
        $target = (int) $data['location_id'];

        if ($source !== $target) {
            $locations = [$source, $target];
            sort($locations);
            // Take the same locks in the same order as server moves and placement.
            Cache::lock("provisioning:location:{$locations[0]}", 30)->block(15, function () use ($locations, $cluster, $data, $source): void {
                Cache::lock("provisioning:location:{$locations[1]}", 30)->block(15, function () use ($cluster, $data, $source): void {
                    $cluster->refresh();

                    if ($cluster->location_id !== $source) {
                        throw ValidationException::withMessages(['location' => __('The cluster location changed. Reload the page and try again.')]);
                    }

                    if (($error = ClusterRequest::locationChangeError($cluster)) !== null) {
                        throw ValidationException::withMessages(['location' => $error]);
                    }

                    $cluster->update($data);
                });
            });
        } else {
            // A settings-only edit must not overwrite a concurrent location change.
            unset($data['location_id']);
            $cluster->update($data);
        }

        $changed = array_values(array_diff(array_keys($cluster->getChanges()), ['updated_at']));
        AuditLog::record('cluster.updated', $request->user(), $cluster, [...self::auditedConnection($cluster), 'changed' => $changed], $request->ip());
        SyncCluster::dispatch($cluster);

        $this->toast('success', 'Cluster updated.');

        return back();
    }

    public function sync(Cluster $cluster): RedirectResponse
    {
        SyncCluster::dispatch($cluster);

        $this->toast('info', 'Sync started.');

        return back();
    }

    /**
     * Remove it from the panel with its nodes; its history stays (docs/adr/0057 §7).
     */
    public function destroy(Request $request, Cluster $cluster, ClusterRemover $remover, #[CurrentUser] User $admin): RedirectResponse
    {
        try {
            $remover->remove($cluster, $admin, self::auditedConnection($cluster), $request->ip());
        } catch (NodeNotRemovable $e) {
            $this->toast('error', $e->getMessage(), $e->replace);

            return back();
        }

        $this->toast('success', 'Cluster removed from the panel. Nothing was changed on Proxmox.');

        return to_route('admin.clusters.index');
    }

    /**
     * Nodes removed from the panel, the latest first (docs/adr/0057 §9).
     *
     * @return list<array<string, mixed>>
     */
    private function removedNodes(): array
    {
        $nodes = Node::query()->inScope()->onlyTrashed()
            ->with(['cluster:id,name,location_id,deleted_at', 'cluster.location:id,name'])
            ->withCount('servers')
            ->latest('deleted_at')->latest('id')
            ->limit(100)
            ->get();

        return array_values($nodes->map(fn (Node $node) => [
            'uuid' => $node->uuid,
            'name' => $node->name,
            'address' => $node->address,
            'cluster' => $node->cluster->name,
            'cluster_removed' => $node->cluster->trashed(),
            'location' => $node->cluster->location->name,
            'servers' => (int) $node->getAttribute('servers_count'),
            'last_seen_at' => $node->last_seen_at?->toIso8601String(),
            'removed_at' => $node->deleted_at?->toIso8601String(),
        ])->all());
    }

    /**
     * Refuse to save a connection Proxmox doesn't accept.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $tokenField  the form field a refused token is reported on
     * @param  string  $hostField  the form field a connection problem is reported on
     */
    private function assertConnectionWorks(array $data, string $tokenField = 'token_id', string $hostField = 'hosts'): void
    {
        /** @var list<string> $hosts */
        $hosts = $data['hosts'];

        $connection = new ProxmoxConnection(
            hosts: $hosts,
            port: (int) $data['port'],
            tokenId: (string) $data['token_id'],
            tokenSecret: (string) $data['token_secret'],
            verifyTls: (bool) $data['verify_tls'],
            timeoutSeconds: 10,
        );

        try {
            $client = $this->clients->make($connection);
            $client->version();
            // /version needs no privileges; /cluster/status needs Sys.Audit like the sync does.
            $client->cluster()->status();
        } catch (ProxmoxTlsVerificationFailed) {
            throw ValidationException::withMessages([
                $hostField => __('The TLS certificate of the Proxmox server could not be verified. Install a valid certificate (e.g. Let\'s Encrypt) or turn off "Verify TLS certificate" on a trusted network.'),
            ]);
        } catch (ProxmoxException $e) {
            if ($e instanceof ProxmoxRequestFailed && $e->status === 403) {
                throw ValidationException::withMessages([
                    $tokenField => __('The API token is missing permissions (:error). Give it at least Sys.Audit on "/" (a role without VM.Audit).', ['error' => $e->getMessage()]),
                ]);
            }

            throw ValidationException::withMessages([
                $hostField => __('Could not connect to Proxmox: :error', ['error' => $e->getMessage()]),
            ]);
        }
    }

    /**
     * vCPU cores and memory booked on a node: what over-commit offers minus
     * what placement still finds free; null while its size is not known.
     *
     * @param  array{cpu_cores: float|null, memory_mib: float|null, servers: int|null}|null  $free
     * @return array{cpu_cores: int|null, memory_mib: int|null}
     */
    private static function booked(Node $node, ?array $free): array
    {
        return [
            'cpu_cores' => $node->cpu_cores === null || $free === null || $free['cpu_cores'] === null ? null
                : (int) round($node->cpu_cores * (float) $node->cpu_overcommit - $free['cpu_cores']),
            'memory_mib' => $node->memory_bytes === null || $free === null || $free['memory_mib'] === null ? null
                : (int) round(intdiv($node->memory_bytes, 1024 ** 2) * (float) $node->memory_overcommit - $free['memory_mib']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clusterProps(Cluster $cluster): array
    {
        return [
            'uuid' => $cluster->uuid,
            'name' => $cluster->name,
            'location' => ['uuid' => $cluster->location->uuid, 'name' => $cluster->location->name],
            'type' => $cluster->type,
            'proxmox_cluster_name' => $cluster->proxmox_cluster_name,
            'hosts' => $cluster->hosts,
            'port' => $cluster->port,
            'token_id' => $cluster->token_id,
            'verify_tls' => $cluster->verify_tls,
            'resource_pool' => $cluster->resource_pool,
            // Moves into it from other clusters (docs/adr/0037 §5); the secret never leaves the panel.
            'incoming_token_id' => $cluster->incoming_token_id,
            'receives_moves' => $cluster->receivesMoves(),
            'tls_fingerprint' => $cluster->tls_fingerprint,
            'is_active' => $cluster->is_active,
            'pve_version' => $cluster->pve_version,
            'nodes_count' => $cluster->getAttribute('nodes_count') ?? $cluster->nodes->count(),
            'last_synced_at' => $cluster->last_synced_at?->toIso8601String(),
            'last_sync_error' => $cluster->last_sync_error,
            'firewall_problem' => $cluster->guestFirewallProblem(),
            // Storage health (docs/adr/0047); Ceph's checks are in Ceph's own English.
            'storage_health' => $cluster->storageHealth(),
            'ceph_health' => $cluster->ceph_health,
            'ceph_checks' => $cluster->ceph_checks ?? [],
            'cpu_overcommit' => (float) $cluster->cpu_overcommit,
            'memory_overcommit' => (float) $cluster->memory_overcommit,
            'disk_overcommit' => (float) $cluster->disk_overcommit,
        ];
    }

    /**
     * The local storages of the cluster's other nodes a copy of $template may
     * go to, as "<node uuid>/<storage>": those Proxmox can copy its disks to.
     *
     * @return list<string>
     */
    private function copyStorages(Cluster $cluster, ProxmoxTemplate $template): array
    {
        // The template's node with its storages, as loaded for the page.
        $source = $cluster->nodes->firstWhere('id', $template->node_id);

        if ($source !== null) {
            $template->setRelation('node', $source);
        }

        return array_values($cluster->nodes
            ->reject(fn (Node $node) => $node->id === $template->node_id)
            ->flatMap(fn (Node $node) => $node->storages
                ->filter(fn (Storage $storage) => $storage->supportsVmDisks() && $storage->is_available && ! $storage->is_shared && $template->copiesTo($storage))
                ->map(fn (Storage $storage) => "{$node->uuid}/{$storage->name}"))
            ->all());
    }

    /**
     * @return Collection<int, array{uuid: string, name: string}>
     */
    private function locationOptions(): Collection
    {
        return Location::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
            ->map(fn (Location $location) => ['uuid' => $location->uuid, 'name' => $location->name]);
    }

    /**
     * How the panel reaches the cluster, without the token's secret.
     *
     * @return array<string, mixed>
     */
    private static function auditedConnection(Cluster $cluster): array
    {
        return $cluster->only(['name', 'hosts', 'port', 'token_id', 'verify_tls', 'resource_pool']);
    }
}
