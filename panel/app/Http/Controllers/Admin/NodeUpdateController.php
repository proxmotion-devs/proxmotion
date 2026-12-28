<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\NodeUpdates;
use App\Http\Controllers\Controller;
use App\Models\Cluster;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The pending updates of the nodes (docs/adr/0099): listed only.
 */
class NodeUpdateController extends Controller
{
    public function index(Request $request, NodeUpdates $updates): Response
    {
        $filters = $request->validate(['cluster' => ['nullable', 'uuid'], 'node' => ['nullable', 'uuid']]);
        $node = isset($filters['node']) ? $updates->node($filters['node']) : null;
        abort_if(isset($filters['node']) && $node === null, 404);

        return Inertia::render('admin/node-updates/Index', [
            'clusters' => $updates->clusters($filters['cluster'] ?? null),
            'options' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name'])->map->only(['uuid', 'name'])->values(),
            'cluster' => $filters['cluster'] ?? null,
            'node' => $node,
        ]);
    }

    public function read(Request $request, NodeUpdates $updates): RedirectResponse
    {
        $updates->readAgain($request->validate(['cluster' => ['nullable', 'uuid']])['cluster'] ?? null);
        $this->toast('info', 'The panel reads the nodes again. The page follows within a few minutes.');

        return back();
    }
}
