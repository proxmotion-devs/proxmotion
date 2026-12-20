<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Overview;
use App\Domain\Installation\SetupProgress;
use App\Domain\Settings\PanelSettings;
use App\Http\Controllers\Controller;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\Node;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SetupProgress $setup): Response
    {
        // All nodes, or the one chosen (docs/adr/0059 §4); an unknown node shows all.
        $node = is_string($request->query('scope')) ? Node::query()->where('uuid', $request->query('scope'))->first() : null;
        $range = in_array($request->query('range'), Overview::RANGES, true) ? (string) $request->query('range') : 'hour';
        $overview = Overview::for(nodeId: $node?->id);
        $tasks = Overview::taskQuery($request);

        return Inertia::render('admin/Dashboard', [
            'scope' => $node?->uuid,
            'range' => $range,
            'nodeOptions' => fn () => Node::query()->with('cluster:id,name')->orderBy('cluster_id')->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id', 'status'])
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
            'disks' => fn () => $node === null ? [] : Overview::disks($node),
            'storage' => fn () => $overview->storage(),
            'storageThresholds' => Overview::storageThresholds(),
            'thresholds' => Overview::thresholds(),
            // The setup order's steps, shown until every one is done.
            'setup' => fn () => $setup->steps(),
            'stats' => fn () => [
                'locations' => Location::query()->count(),
                'clusters' => Cluster::query()->count(),
            ],
        ]);
    }
}
