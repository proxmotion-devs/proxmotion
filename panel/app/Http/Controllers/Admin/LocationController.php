<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LocationRequest;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\ServerMove;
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
            'clusters' => $location->clusters()->count(),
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
        $location->delete();

        $this->toast('success', 'Location deleted.');

        return to_route('admin.locations.index');
    }
}
