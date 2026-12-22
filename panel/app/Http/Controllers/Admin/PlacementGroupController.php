<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\NodeStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlacementGroupRequest;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Node;
use App\Models\PlacementGroup;
use App\Models\Storage;
use App\Provisioning\Placement\NodePlacer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Placement groups (docs/adr/0020): named sets of nodes and storages that
 * packages and new servers target. Panel only, nothing changes on Proxmox.
 */
class PlacementGroupController extends Controller
{
    public function index(NodePlacer $placer): Response
    {
        return Inertia::render('admin/placement-groups/Index', [
            'groups' => PlacementGroup::query()->inScope()
                ->with(['location:id,uuid,name', 'nodes:id,name', 'storages:id,name,node_id'])
                ->withCount('packages')
                ->orderBy('name')
                ->get()
                ->map(fn (PlacementGroup $group) => [
                    'uuid' => $group->uuid,
                    'name' => $group->name,
                    'description' => $group->description,
                    'location' => ['uuid' => $group->location->uuid, 'name' => $group->location->name],
                    'node_ids' => $group->nodes->pluck('id'),
                    'storage_ids' => $group->storages->pluck('id'),
                    'packages_count' => $group->getAttribute('packages_count'),
                ]),
            'locations' => Location::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Location $location) => ['value' => $location->uuid, 'label' => $location->name]),
            // Not nodes Proxmox no longer reports, unless a group still has them (docs/adr/0057).
            'nodes' => function () use ($placer) {
                $nodes = Node::query()->inScope()
                    ->where(fn ($query) => $query->where('status', '!=', NodeStatus::Unknown)->orWhereHas('placementGroups'))
                    ->with(['cluster:id,name,location_id', 'cluster.location:id,uuid', 'storages' => fn ($query) => $query->orderBy('name')])
                    ->orderBy('name')
                    ->get();
                $freeDisk = $placer->preloadStorageFreeMib($nodes);

                return $nodes->map(fn (Node $node) => [
                    'id' => $node->id,
                    'name' => $node->name,
                    'cluster' => $node->cluster->name,
                    'location' => $node->cluster->location->uuid,
                    'maintenance' => $node->is_maintenance,
                    'storages' => $node->storages
                        ->filter(fn (Storage $storage) => $storage->supportsVmDisks())
                        ->map(fn (Storage $storage) => [
                            'id' => $storage->id,
                            'name' => $storage->name,
                            'type' => $storage->type,
                            'use_for_servers' => $storage->use_for_servers,
                            'free_mib' => max(0, (int) ($freeDisk[$storage->id] ?? 0)),
                        ])
                        ->values(),
                ]);
            },
        ]);
    }

    public function store(PlacementGroupRequest $request): RedirectResponse
    {
        $location = $request->location();

        $this->withLocationLocks([$location->id], function () use ($request, $location): void {
            $this->assertNodesInLocation($request->nodeIds(), $location->id);

            DB::transaction(function () use ($request): void {
                $group = PlacementGroup::create($request->groupData());
                $group->nodes()->sync($request->nodeIds());
                $group->storages()->sync($request->storageIds());
                AuditLog::record('placement_group.created', $request->user(), $group, ['name' => $group->name, 'nodes' => $group->nodes()->pluck('name')->all()], $request->ip());
            });
        });

        $this->toast('success', 'Placement group created.');

        return to_route('admin.placement-groups.index');
    }

    public function update(PlacementGroupRequest $request, PlacementGroup $placementGroup): RedirectResponse
    {
        $location = $request->location();
        $locks = array_values(array_unique([$placementGroup->location_id, $location->id]));
        sort($locks);

        $this->withLocationLocks($locks, function () use ($request, $placementGroup, $location): void {
            $this->assertNodesInLocation($request->nodeIds(), $location->id);

            DB::transaction(function () use ($request, $placementGroup): void {
                $placementGroup->update($request->groupData());
                $placementGroup->nodes()->sync($request->nodeIds());
                $placementGroup->storages()->sync($request->storageIds());
                AuditLog::record('placement_group.updated', $request->user(), $placementGroup, ['name' => $placementGroup->name, 'nodes' => $placementGroup->nodes()->pluck('name')->all()], $request->ip());
            });
        });

        $this->toast('success', 'Placement group updated.');

        return to_route('admin.placement-groups.index');
    }

    /**
     * @param  list<int>  $locationIds  sorted ascending
     * @param  \Closure(): void  $work
     */
    private function withLocationLocks(array $locationIds, \Closure $work): void
    {
        $id = array_shift($locationIds);

        if ($id === null) {
            $work();

            return;
        }

        Cache::lock("provisioning:location:{$id}", 30)->block(15, fn () => $this->withLocationLocks($locationIds, $work));
    }

    /**
     * @param  list<int>  $nodeIds
     */
    private function assertNodesInLocation(array $nodeIds, int $locationId): void
    {
        $outside = Node::query()->whereIn('id', $nodeIds)
            ->whereDoesntHave('cluster', fn ($query) => $query->where('location_id', $locationId))
            ->exists()
            // Nodes outside the administrator's scope look like missing ones (docs/adr/0067 §2.5).
            || Node::query()->inScope()->whereIn('id', $nodeIds)->count() !== count(array_unique($nodeIds));

        if ($outside) {
            throw ValidationException::withMessages(['node_ids' => __('Choose only nodes of clusters in this location.')]);
        }
    }

    public function destroy(Request $request, PlacementGroup $placementGroup): RedirectResponse
    {
        // Packages would silently fall back to any node (docs/adr/0020 §5).
        $packages = $placementGroup->packages()->count();

        if ($packages > 0) {
            $this->toast('error', ':count packages use this placement group. Remove it from them first.', ['count' => (string) $packages]);

            return back();
        }

        AuditLog::record('placement_group.deleted', $request->user(), $placementGroup, ['name' => $placementGroup->name, 'nodes' => $placementGroup->nodes()->pluck('name')->all()], $request->ip());
        $placementGroup->delete();

        $this->toast('success', 'Placement group deleted.');

        return to_route('admin.placement-groups.index');
    }
}
