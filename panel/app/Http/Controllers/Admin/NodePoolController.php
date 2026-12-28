<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NodePoolIndexRequest;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\NodePool;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class NodePoolController extends Controller
{
    private const int PER_PAGE = 25;

    /** The storage pools of every node the administrator may see (docs/adr/0102). */
    public function index(NodePoolIndexRequest $request): Response
    {
        $filters = $request->filters();
        $node = $filters['node'] === null ? null : Node::query()->inScope()->where('uuid', $filters['node'])->firstOrFail();

        return Inertia::render('admin/pools/Index', [
            'pools' => $request->pools()->with('node.cluster')->paginate(self::PER_PAGE)->withQueryString()
                ->through(fn (NodePool $pool): array => [
                    ...$pool->describe(),
                    'node' => ['uuid' => $pool->node->uuid, 'name' => $pool->node->name, 'cluster' => $pool->node->cluster->name],
                ]),
            'counts' => NodePoolIndexRequest::counts(),
            'filters' => $filters,
            'clusters' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name]),
            'node' => $node?->only(['uuid', 'name']),
            'nodes' => Node::query()->inScope()->whereHas('cluster', fn (Builder $query) => $query->whereNull('deleted_at'))
                ->with(['cluster:id,name', 'disks' => fn ($query) => $query->inScope()->where('is_present', true)
                    ->where(fn (Builder $unused) => $unused->whereNull('used')->orWhere('used', ''))
                    ->orderBy('devpath')->select(['id', 'node_id', 'devpath', 'model', 'serial', 'size_bytes'])])
                ->orderBy('name')->get(['id', 'uuid', 'name', 'cluster_id'])
                ->map(fn (Node $node): array => [
                    'uuid' => $node->uuid, 'name' => $node->name, 'cluster' => $node->cluster->name,
                    'disks' => $node->disks->map(fn (NodeDisk $disk) => $disk->only(['id', 'devpath', 'model', 'serial', 'size_bytes'])),
                ]),
        ]);
    }

    /** Forget only a missing pool, even if a sync just found it again. */
    public function destroy(Request $request, NodePool $pool, #[CurrentUser] User $admin): RedirectResponse
    {
        DB::transaction(function () use ($request, $pool, $admin): void {
            $missing = NodePool::query()->inScope()->lockForUpdate()->findOrFail($pool->id);
            abort_if($missing->is_present, 409, __('Proxmox still reports this pool.'));

            AuditLog::record('node_pool.forgotten', $admin, $missing->node, $missing->identity(), $request->ip());
            $missing->delete();
        });

        $this->toast('success', 'Pool forgotten.');

        return back();
    }
}
