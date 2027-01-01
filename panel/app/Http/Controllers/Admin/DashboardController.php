<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Overview;
use App\Domain\Extensions\DeviceInventory;
use App\Domain\Extensions\Modules;
use App\Domain\Installation\SetupProgress;
use App\Domain\Settings\PanelSettings;
use App\Enums\Permission;
use App\Http\Authorization\RoutePermissions;
use App\Http\Controllers\Controller;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Where an administrator without the dashboard lands, in menu order.
     */
    private const LANDINGS = [
        'admin.servers.index', 'admin.drifts.index', 'admin.reports.index', 'admin.locations.index',
        'admin.clusters.index', 'admin.ip-pools.index', 'admin.os-templates.index', 'admin.packages.index',
        'admin.apps.index', 'admin.billing-systems.index', 'admin.users.index', 'admin.settings.index',
    ];

    public function __invoke(Request $request, SetupProgress $setup): Response|RedirectResponse
    {
        $user = $request->user();

        // The panel's home page for everyone (docs/adr/0067 §1.9): without the dashboard,
        // the first page they may open, else Help with a note that nobody gave them access yet.
        if (! $user instanceof User || ! $user->hasPermission(Permission::DashboardView)) {
            foreach (self::LANDINGS as $name) {
                if ($user instanceof User && RoutePermissions::allowsName($name, fn (Permission $p): bool => $user->hasPermission($p))) {
                    return to_route($name);
                }
            }

            $this->toast('warning', 'Your account has no permissions yet. Ask an administrator of this panel to give you a role.');

            return to_route('admin.help');
        }

        // All nodes, or the one chosen (docs/adr/0059 §4); an unknown node shows all.
        $node = is_string($request->query('scope')) ? Node::query()->inScope()->where('uuid', $request->query('scope'))->first() : null;
        $range = in_array($request->query('range'), Overview::RANGES, true) ? (string) $request->query('range') : 'hour';
        $overview = Overview::for(nodeId: $node?->id);
        $tasks = Overview::taskQuery($request);

        return Inertia::render('admin/Dashboard', [
            'moduleWidgets' => fn () => $node === null ? app(Modules::class)->widgets($user) : [],
            'scope' => $node?->uuid,
            'range' => $range,
            'nodeOptions' => fn () => Node::query()->inScope()->with('cluster:id,name')->orderBy('cluster_id')->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id', 'status'])
                ->map(fn (Node $option) => ['uuid' => $option->uuid, 'name' => $option->name, 'cluster' => $option->cluster->name, 'status' => $option->status->value])->values(),
            // Reloaded every 15–30 s while the page is visible (docs/adr/0059 §4).
            'refreshSeconds' => max(15, min(30, (int) PanelSettings::get('dashboard_refresh_seconds'))),
            'live' => fn () => $overview->live(),
            'history' => fn () => $overview->history($range),
            'recentTasks' => fn () => $overview->tasks($tasks['limit'], $tasks['source'], $tasks['status']),
            'tasksQuery' => $tasks,
            'guestTraffic' => fn () => $overview->traffic(),
            'scopedServers' => fn () => $overview->servers(),
            'top' => fn () => $overview->top(),
            'ipAddresses' => fn () => Overview::ipAddresses(),
            'devices' => fn () => $user->hasPermission(Permission::ExtensionsView) ? DeviceInventory::dashboard($node, $user->hasPermission(Permission::NodesView)) : null,
            'disks' => fn () => $node === null ? [] : Overview::disks($node),
            'storage' => fn () => $overview->storage(),
            'storageThresholds' => Overview::storageThresholds(),
            'thresholds' => Overview::thresholds(),
            // The setup order's steps, shown until every one is done.
            'setup' => fn () => $setup->steps(),
            'stats' => fn () => [
                'locations' => Location::query()->inScope()->count(),
                'clusters' => Cluster::query()->inScope()->count(),
            ],
        ]);
    }
}
