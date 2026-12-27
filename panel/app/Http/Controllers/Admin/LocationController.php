<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LocationRequest;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\ServerMove;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LocationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/locations/Index', [
            'locations' => Location::query()->inScope()
                ->withCount(['clusters', 'ipPools'])
                ->orderBy('name')
                ->get()
                ->map(fn (Location $location) => [
                    'uuid' => $location->uuid,
                    'name' => $location->name,
                    'code' => $location->code,
                    'country_code' => $location->country_code,
                    'description' => $location->description,
                    'hostname_template' => $location->hostname_template,
                    'protected_networks' => $location->protected_networks ?? [],
                    'clusters_count' => $location->getAttribute('clusters_count'),
                    'ip_pools_count' => $location->getAttribute('ip_pools_count'),
                ]),
        ]);
    }

    public function store(LocationRequest $request): RedirectResponse
    {
        // A new location is outside every limited scope (docs/adr/0067 §2.6).
        abort_unless($request->user()?->hasUnrestrictedScope() === true, 403);

        $location = Location::create($request->locationData());
        AuditLog::record('location.created', $request->user(), $location, ['name' => $location->name, 'code' => $location->code], $request->ip());

        $this->toast('success', 'Location created.');

        return to_route('admin.locations.index');
    }

    public function update(LocationRequest $request, Location $location): RedirectResponse
    {
        $location->update($request->locationData());
        AuditLog::record('location.updated', $request->user(), $location, ['name' => $location->name, 'code' => $location->code], $request->ip());

        $this->toast('success', 'Location updated.');

        return to_route('admin.locations.index');
    }

    public function destroy(Request $request, Location $location): RedirectResponse
    {
        $counts = [
            // Removed ones count while they hold history; the others go with the location.
            'clusters' => $location->clusters()->count() + self::removedClusters($location)
                ->where(fn (Builder $query) => $query->has('servers')
                    ->orWhereIn('id', ServerMove::query()->select('source_cluster_id'))
                    ->orWhereIn('id', ServerMove::query()->select('target_cluster_id')))
                ->count(),
            'pools' => $location->ipPools()->count(),
            'servers' => $location->servers()->count(),
            'groups' => $location->placementGroups()->count(),
            'moves' => ServerMove::query()->inScope()
                ->where(fn ($query) => $query->where('source_location_id', $location->id)->orWhere('target_location_id', $location->id))
                ->count(),
        ];

        if (array_sum($counts) > 0) {
            $this->toast(
                'error',
                'This location still has :clusters clusters, :pools IP pools, :groups placement groups, :servers servers and :moves recorded server moves. Remove them first.',
                array_map(strval(...), $counts),
            );

            return back();
        }

        AuditLog::record('location.deleted', $request->user(), $location, ['name' => $location->name, 'code' => $location->code], $request->ip());
        self::removedClusters($location)->forceDelete();
        $location->delete();

        $this->toast('success', 'Location deleted.');

        return to_route('admin.locations.index');
    }

    /**
     * Clusters of the location removed from the panel (docs/adr/0057 §7).
     *
     * @return Builder<Cluster>
     */
    private static function removedClusters(Location $location): Builder
    {
        return Cluster::onlyTrashed()->where('location_id', $location->id);
    }
}
