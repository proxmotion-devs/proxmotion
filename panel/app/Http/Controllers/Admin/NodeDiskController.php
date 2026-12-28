<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Dashboard\Overview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NodeDiskIndexRequest;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NodeDiskController extends Controller
{
    private const int PER_PAGE = 25;

    /** The physical disks of every node the administrator may see (docs/adr/0101). */
    public function index(NodeDiskIndexRequest $request): Response
    {
        $filters = $request->filters();
        $node = $filters['node'] === null ? null : Node::query()->inScope()->where('uuid', $filters['node'])->firstOrFail();
        $thresholds = Overview::thresholds();

        return Inertia::render('admin/disks/Index', [
            'disks' => $request->disks()->with('node.cluster')->paginate(self::PER_PAGE)->withQueryString()
                ->through(fn (NodeDisk $disk): array => [
                    ...$disk->describe(),
                    'node' => ['uuid' => $disk->node->uuid, 'name' => $disk->node->name, 'cluster' => $disk->node->cluster->name],
                ]),
            'counts' => NodeDiskIndexRequest::counts(),
            'filters' => $filters,
            'clusters' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name]),
            'node' => $node?->only(['uuid', 'name']),
            'thresholds' => ['temperature_warning' => $thresholds['temperature_warning'], 'temperature_critical' => $thresholds['temperature_critical']],
        ]);
    }

    /**
     * Forget a disk Proxmox no longer reports, e.g. after it was replaced (docs/adr/0047).
     */
    public function destroy(Request $request, NodeDisk $disk, #[CurrentUser] User $admin): RedirectResponse
    {
        abort_if($disk->is_present, 409, __('Proxmox still reports this disk.'));

        AuditLog::record('node_disk.forgotten', $admin, $disk->node, [
            'devpath' => $disk->devpath,
            'model' => $disk->model,
            'serial' => $disk->serial,
        ], $request->ip());

        $disk->delete();

        $this->toast('success', 'Disk forgotten.');

        return back();
    }
}
