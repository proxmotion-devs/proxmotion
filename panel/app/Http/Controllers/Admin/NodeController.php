<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Overview;
use App\Domain\Energy\EnergyOverview;
use App\Domain\Extensions\DeviceInventory;
use App\Domain\Infrastructure\ContainerCatalog;
use App\Domain\Infrastructure\NodeNotRemovable;
use App\Domain\Infrastructure\NodeRemover;
use App\Domain\Infrastructure\NodeSystemReader;
use App\Domain\Notes\InternalNotes;
use App\Domain\Servers\ListedPowerStates;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Enums\NodeStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NodeEvacuationRequest;
use App\Http\Requests\Admin\NodeRequest;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\Moves\MoveTarget;
use App\Provisioning\Moves\NodeEvacuation;
use App\Provisioning\Moves\OpenWork;
use App\Provisioning\Moves\ServerMover;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class NodeController extends Controller
{
    /**
     * One node's live figures, history, storages, disks and tasks (docs/adr/0059 §6).
     */
    public function show(Request $request, Node $node, ListedPowerStates $powerStates, #[CurrentUser] User $user): Response
    {
        $node->load(['cluster:id,uuid,name,location_id', 'cluster.location:id,uuid,name', 'storages' => fn ($query) => $query->orderBy('name')]);
        $range = in_array($request->query('range'), Overview::RANGES, true) ? (string) $request->query('range') : 'hour';
        $overview = Overview::for(nodeId: $node->id);
        // The panel's servers whose disk each storage holds.
        $serversOn = Overview::serversOn($node->storages->modelKeys());

        return Inertia::render('admin/nodes/Show', [
            'node' => [
                'uuid' => $node->uuid,
                'name' => $node->name,
                'status' => $node->status,
                'is_maintenance' => $node->is_maintenance,
                'address' => $node->address,
                'disk_health_error' => $node->disk_health_error,
                'cpu_cores' => $node->cpu_cores,
                'memory_bytes' => $node->memory_bytes,
                'cluster' => ['uuid' => $node->cluster->uuid, 'name' => $node->cluster->name],
                'location' => ['uuid' => $node->cluster->location->uuid, 'name' => $node->cluster->location->name],
            ],
            'energy' => fn () => $user->hasPermission(Permission::EnergyView) ? (new EnergyOverview)->node($node) : null,
            'hardware' => fn () => DeviceInventory::hardware($node, $user->hasPermission(Permission::ExtensionsView)),
            'system' => [...NodeSystemReader::describe($node), 'pending_updates' => $node->packageReport()->value('updates_count')],
            'notes' => fn () => InternalNotes::describe($node),
            'range' => $range,
            'refreshSeconds' => max(15, min(30, (int) PanelSettings::get('dashboard_refresh_seconds'))),
            'live' => fn () => $overview->live(),
            'history' => fn () => $overview->history($range),
            'recentTasks' => fn () => $overview->tasks(),
            'servers' => fn () => $overview->servers(),
            'disks' => fn () => Overview::disks($node),
            'storages' => $node->storages->map(fn (Storage $storage) => [
                'servers' => $serversOn[$storage->id] ?? [],
                'id' => $storage->id,
                'name' => $storage->name,
                'type' => $storage->type,
                'is_shared' => $storage->is_shared,
                'is_available' => $storage->is_available,
                'total_bytes' => $storage->total_bytes,
                'used_bytes' => $storage->used_bytes,
                'health' => $storage->health,
                'health_problems' => $storage->health_problems ?? [],
                'metadata_used_bytes' => $storage->metadata_used_bytes,
                'metadata_total_bytes' => $storage->metadata_total_bytes,
                'disk_backing' => $storage->disk_backing,
                'disk_devpaths' => $storage->disk_devpaths ?? [],
                'disk_guessed' => $storage->disk_guessed,
            ])->values(),
            'thresholds' => Overview::thresholds(),
            'storageThresholds' => Overview::storageThresholds(),
            'evacuation' => fn () => self::evacuation($node, $powerStates),
        ]);
    }

    /**
     * What "Move servers off this node" offers: the node's servers with why one
     * cannot move now, and the other nodes of its cluster with their storages.
     *
     * @return array<string, mixed>
     */
    private static function evacuation(Node $node, ListedPowerStates $powerStates): array
    {
        $servers = Server::query()->occupying()->where('node_id', $node->id)->orderBy('hostname')->get();
        $power = $powerStates->read($servers);
        $work = OpenWork::of($servers);
        $targets = Node::query()->inScope()
            ->where('cluster_id', $node->cluster_id)
            ->whereKeyNot($node->id)
            ->with(['storages' => fn ($query) => $query->where('is_available', true)->orderBy('name')])
            ->orderBy('name')
            ->get();

        return [
            'servers' => $servers->map(function (Server $server) use ($power, $work): array {
                $refusal = $server->guest_type === GuestType::Lxc ? 'Containers are not moved with the others.' : ServerMover::serverRefusal($server, $work);

                return [
                    'uuid' => $server->uuid,
                    'hostname' => $server->hostname,
                    'vmid' => $server->vmid,
                    'status' => $server->status,
                    'power' => $power[$server->uuid] ?? null,
                    'routed' => $work->hasRoutedAddresses($server),
                    'refusal' => $refusal === null ? null : __($refusal),
                ];
            })->values(),
            'targets' => $targets->map(fn (Node $target) => [
                'value' => $target->uuid,
                'label' => $target->name,
                'online' => $target->status === NodeStatus::Online,
                'maintenance' => $target->is_maintenance,
                'storages' => $target->storages
                    ->filter(fn (Storage $storage) => $storage->supportsVmDisks())
                    ->map(fn (Storage $storage) => ['name' => $storage->name, 'type' => $storage->type, 'shared' => $storage->is_shared])
                    ->values(),
            ])->values(),
        ];
    }

    /**
     * Move chosen servers to another node of the cluster, e.g. before the
     * node's updates; optionally put the node into maintenance first, so no
     * new server is placed on it meanwhile.
     */
    public function evacuate(NodeEvacuationRequest $request, Node $node, NodeEvacuation $evacuation, #[CurrentUser] User $admin): RedirectResponse
    {
        if ($request->boolean('maintenance') && ! $node->is_maintenance) {
            $node->update(['is_maintenance' => true]);
        }

        $target = Node::query()->inScope()->where('uuid', $request->string('target_node')->toString())->sole();
        $storage = $request->filled('storage') ? $request->string('storage')->toString() : null;
        $results = $evacuation->queue($node, $request->serverUuids(), new MoveTarget(node: $target, storage: $storage, routedConfirmed: $request->boolean('routed_confirmed')), $admin, $request->ip());

        Inertia::flash('evacuation', $results);
        $queued = count(array_filter($results, fn (array $result) => $result['move'] !== null));
        $this->toast($queued > 0 ? 'success' : 'error', 'Moves queued: :queued of :total.', ['queued' => (string) $queued, 'total' => (string) count($results)]);

        return back();
    }

    public function containerTemplates(Node $node, ContainerCatalog $catalog): JsonResponse
    {
        return response()->json($catalog->options($node));
    }

    /**
     * Update the placement settings of a node. Everything else comes from the sync.
     */
    public function update(NodeRequest $request, Node $node): RedirectResponse
    {
        DB::transaction(function () use ($request, $node): void {
            // Looked at again under the lock a planned maintenance begins with.
            $current = Node::query()->whereKey($node->id)->lockForUpdate()->firstOrFail();
            $request->refuseEndingMaintenance($current);
            $current->update($request->validated());
            AuditLog::record('node.updated', $request->user(), $current, ['node' => $current->name], $request->ip());
        });

        $this->toast('success', 'Node :name updated.', ['name' => $node->name]);

        return back();
    }

    /**
     * Remove a node Proxmox no longer reports from the panel (docs/adr/0057).
     */
    public function destroy(Request $request, Node $node, NodeRemover $remover, #[CurrentUser] User $admin): RedirectResponse
    {
        try {
            $remover->remove($node, $admin, $request->ip());
        } catch (NodeNotRemovable $e) {
            $this->toast('error', $e->getMessage(), $e->replace);

            return back();
        }

        $this->toast('success', 'Node :name removed from the panel. Nothing was changed on Proxmox.', ['name' => $node->name]);

        return back();
    }
}
