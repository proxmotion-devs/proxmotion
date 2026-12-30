<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationKind;
use App\Enums\NodeStatus;
use App\Enums\PowerAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkOperationRequest;
use App\Jobs\AdvanceBulkOperation;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\BulkOperationItem;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Provisioning\Bulk\BulkOperations;
use App\Provisioning\Bulk\BulkPlanner;
use App\Provisioning\Bulk\BulkSpec;
use App\Provisioning\Bulk\EvacuationSource;
use App\Provisioning\Bulk\PlannedItem;
use App\Provisioning\Moves\ServerMover;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operations on many servers: their plan, their progress and steering them
 * (docs/adr/0093).
 */
final class BulkOperationController extends Controller
{
    public function index(#[CurrentUser] User $admin): Response
    {
        $operations = BulkOperation::query()->inScope()->with(['user:id,name', 'sourceNode:id,name'])
            ->withCount([
                'items',
                'items as succeeded_count' => fn (Builder $query) => $query->where('status', BulkItemStatus::Succeeded),
                'items as failed_count' => fn (Builder $query) => $query->where('status', BulkItemStatus::Failed),
            ])
            ->latest('id')->paginate(25);

        return Inertia::render('admin/bulk-operations/Index', [
            'operations' => $operations->through(fn (BulkOperation $operation) => [
                ...self::describe($operation),
                'total' => (int) $operation->getAttribute('items_count'),
                'succeeded' => (int) $operation->getAttribute('succeeded_count'),
                'failed' => (int) $operation->getAttribute('failed_count'),
            ]),
        ]);
    }

    public function create(BulkOperationRequest $request, BulkPlanner $planner, #[CurrentUser] User $admin): Response|RedirectResponse
    {
        $spec = $request->spec();
        $this->authorizeSpec($admin, $spec);
        $servers = self::chosen($request, $spec);

        if ($servers->isEmpty()) {
            $this->toast('info', 'No servers to plan for.');

            return $spec->sourceNode === null ? to_route('admin.servers.index') : to_route('admin.nodes.show', $spec->sourceNode);
        }

        $total = $spec->sourceNode === null ? $servers->count() : (new EvacuationSource($spec->sourceNode, $spec->sourceStorage))->servers()->count();

        return Inertia::render('admin/bulk-operations/Create', [
            'requestUuid' => (string) Str::uuid(),
            'spec' => [
                'kind' => $spec->kind,
                'action' => $spec->action,
                'target' => $spec->target?->uuid,
                'storage' => $spec->storage,
                'node' => $spec->sourceNode?->uuid,
                'source_storage' => $spec->sourceStorage,
                'routed_confirmed' => $spec->routedConfirmed,
            ],
            'source' => $spec->sourceNode === null ? null : [
                'node' => $spec->sourceNode->name,
                'storage' => $spec->sourceStorage,
                'is_maintenance' => $spec->sourceNode->is_maintenance,
                'total' => $total,
            ],
            'actions' => array_values(array_filter(
                BulkOperationRequest::ACTIONS,
                fn (PowerAction $action) => $admin->hasPermission(BulkOperation::permissionFor(BulkOperationKind::Power, $action, false)),
            )),
            'plan' => array_map(self::planned(...), $planner->plan($spec, $servers)),
            'targets' => $spec->kind === BulkOperationKind::Move ? self::targets($servers, $spec) : [],
            'storages' => self::storages($spec, $servers),
            'maxConcurrency' => BulkOperation::MAX_CONCURRENCY,
            'maxServers' => BulkOperation::MAX_SERVERS,
        ]);
    }

    public function store(BulkOperationRequest $request, BulkOperations $operations, #[CurrentUser] User $admin): RedirectResponse
    {
        $spec = $request->spec();
        $this->authorizeSpec($admin, $spec);
        $servers = self::chosen($request, $spec);

        if ($servers->isEmpty()) {
            throw ValidationException::withMessages(['servers' => __('None of these servers is there any more. Open the plan again.')]);
        }

        $operation = $operations->submit($admin, $request->string('request_uuid')->toString(), $spec, $servers, $request->integer('concurrency'), $request->ip(), function () use ($request, $spec, $admin): void {
            // Only with a new operation: the form sent again must not close a node that was opened since.
            if ($request->boolean('maintenance') && $spec->sourceNode !== null && $spec->sourceStorage === null && ! $spec->sourceNode->is_maintenance) {
                $spec->sourceNode->update(['is_maintenance' => true]);
                AuditLog::record('node.updated', $admin, $spec->sourceNode, ['node' => $spec->sourceNode->name, 'is_maintenance' => true], $request->ip());
            }
        });
        AdvanceBulkOperation::dispatch($operation->id);

        return to_route('admin.bulk-operations.show', $operation);
    }

    public function show(BulkOperation $operation, #[CurrentUser] User $admin): Response
    {
        $operation->load(['user:id,name', 'sourceNode']);
        $items = $operation->items()->with(['server:id,uuid,hostname,vmid,status,node_id', 'targetNode:id,name', 'task:id,uuid,status,type,steps,started_at,finished_at'])->orderBy('position')->get();

        return Inertia::render('admin/bulk-operations/Show', [
            'operation' => [
                ...self::describe($operation),
                'concurrency' => $operation->concurrency,
                'can_manage' => $admin->hasPermission($operation->permission()),
            ],
            'items' => $items->map(fn (BulkOperationItem $item) => [
                'position' => $item->position,
                'hostname' => $item->server->hostname ?? $item->hostname,
                'server' => $item->server?->uuid,
                'vmid' => $item->server?->vmid,
                'status' => $item->status,
                'target' => $item->targetNode?->name,
                'storage' => $item->target_storage,
                'step' => $item->status === BulkItemStatus::Running && $item->task !== null ? collect($item->task->steps)->last()['key'] ?? null : null,
                'error' => $item->error === null ? null : __($item->error, $item->error_parameters ?? []),
                'waiting' => $item->status === BulkItemStatus::Pending && $item->retry_at !== null,
                'started_at' => $item->started_at?->toIso8601String(),
                'finished_at' => $item->finished_at?->toIso8601String(),
                'can_retry' => $item->server !== null && in_array($item->status, [BulkItemStatus::Failed, BulkItemStatus::Cancelled], true),
            ])->values(),
            'remaining' => fn () => self::remaining($operation, $items),
        ]);
    }

    public function pause(Request $request, BulkOperation $operation, BulkOperations $operations, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->authorizeOperation($admin, $operation);
        $operations->setPaused($operation, true, $admin, $request->ip());

        return back();
    }

    public function resume(Request $request, BulkOperation $operation, BulkOperations $operations, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->authorizeOperation($admin, $operation);

        if ($operations->setPaused($operation, false, $admin, $request->ip())) {
            AdvanceBulkOperation::dispatch($operation->id);
        }

        return back();
    }

    public function cancel(Request $request, BulkOperation $operation, BulkOperations $operations, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->authorizeOperation($admin, $operation);

        if ($operations->cancel($operation, $admin, $request->ip())) {
            AdvanceBulkOperation::dispatch($operation->id);
        }

        return back();
    }

    public function retry(Request $request, BulkOperation $operation, BulkOperations $operations, #[CurrentUser] User $admin): RedirectResponse
    {
        $this->authorizeOperation($admin, $operation);
        $position = $request->validate(['position' => ['nullable', 'integer', 'min:1']])['position'] ?? null;

        if ($operations->retry($operation, $position === null ? null : (int) $position, $admin, $request->ip()) > 0) {
            AdvanceBulkOperation::dispatch($operation->id);
        }

        return back();
    }

    private function authorizeSpec(User $admin, BulkSpec $spec): void
    {
        abort_unless($admin->hasPermission($spec->permission()), 403);
    }

    private function authorizeOperation(User $admin, BulkOperation $operation): void
    {
        abort_unless($admin->hasPermission($operation->permission()), 403);
    }

    /** @return Collection<int, Server> */
    private static function chosen(BulkOperationRequest $request, BulkSpec $spec): Collection
    {
        $uuids = $request->serverUuids();
        $query = $spec->sourceNode === null
            ? Server::query()->inScope()->occupying()
            : (new EvacuationSource($spec->sourceNode, $spec->sourceStorage))->servers();

        // Without a source only what was ticked; with one, everything on it unless some were.
        return $query
            ->when($uuids !== [] || $spec->sourceNode === null, fn (Builder $query) => $query->whereIn('uuid', $uuids))
            ->orderBy('hostname')->orderBy('id')
            ->limit(BulkOperation::MAX_SERVERS)
            ->get();
    }

    /** @return array<string, mixed> */
    private static function planned(PlannedItem $item): array
    {
        $server = $item->server;

        return [
            'uuid' => $server->uuid,
            'hostname' => $server->hostname,
            'vmid' => $server->vmid,
            'power' => $item->power,
            'cpu_cores' => $server->cpu_cores,
            'memory_mib' => $server->memory_mib,
            'disk_mib' => $server->disk_mib,
            'node' => $server->node->name,
            'storage' => $server->storage?->name,
            'refusal' => $item->refusal === null ? null : __($item->refusal, $item->parameters),
            'target' => $item->node?->name,
            'target_storage' => $item->storage,
            'copies_disk' => $item->copiesDisk,
            'keeps_vmid' => $item->keepsVmid,
        ];
    }

    /**
     * Nodes a move may name: of the servers' clusters, and of others in
     * their location when moves between clusters are on.
     *
     * @param  Collection<int, Server>  $servers
     * @return list<array<string, mixed>>
     */
    private static function targets(Collection $servers, BulkSpec $spec): array
    {
        $nodes = Node::query()->inScope()
            ->whereHas('cluster', fn (Builder $query) => $query->where('is_active', true)
                ->where(fn (Builder $query) => $query->whereIn('id', $servers->pluck('cluster_id')->unique()->values()->all())
                    ->when(ServerMover::crossClusterEnabled(), fn (Builder $query) => $query->orWhereIn('location_id', $servers->pluck('location_id')->unique()->values()->all()))))
            ->when($spec->sourceNode !== null, fn (Builder $query) => $query->whereKeyNot($spec->sourceNode?->id))
            ->with('cluster:id,name')->orderBy('name')->get();

        return array_values($nodes->map(fn (Node $node) => [
            'value' => $node->uuid,
            'label' => $node->name,
            'cluster' => $node->cluster->name,
            'online' => $node->status === NodeStatus::Online,
            'maintenance' => $node->is_maintenance,
        ])->all());
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return list<array{name: string, type: string, shared: bool}>
     */
    private static function storages(BulkSpec $spec, Collection $servers): array
    {
        $nodeIds = match (true) {
            $spec->kind === BulkOperationKind::MoveDisk => $servers->pluck('node_id')->unique()->values()->all(),
            $spec->kind === BulkOperationKind::Move && $spec->target !== null => [$spec->target->id],
            default => [],
        };

        return array_values(Storage::query()->whereIn('node_id', $nodeIds)->where('is_available', true)
            ->when($spec->sourceStorage !== null, fn (Builder $query) => $query->where('name', '!=', $spec->sourceStorage))
            ->orderBy('name')->get()
            ->filter(fn (Storage $storage) => $storage->supportsVmDisks())
            ->unique('name')
            ->map(fn (Storage $storage) => ['name' => $storage->name, 'type' => $storage->type, 'shared' => $storage->is_shared])
            ->all());
    }

    /** @return array<string, mixed> */
    private static function describe(BulkOperation $operation): array
    {
        return [
            'uuid' => $operation->uuid,
            'kind' => $operation->kind,
            'action' => $operation->powerAction(),
            'status' => $operation->status,
            // Cancelled or paused, but some servers are still being worked on.
            'settled' => $operation->finished_at !== null,
            'source_node' => $operation->sourceNode?->name,
            'source_storage' => $operation->source_storage,
            'user' => $operation->user?->name,
            'created_at' => $operation->created_at?->toIso8601String(),
            'finished_at' => $operation->finished_at?->toIso8601String(),
        ];
    }

    /**
     * What is still on the node or storage being emptied, whether it was part of
     * the operation or not: it is empty only when this is.
     *
     * @param  Collection<int, BulkOperationItem>  $items
     * @return array{total: int, servers: list<array<string, mixed>>}|null
     */
    private static function remaining(BulkOperation $operation, Collection $items): ?array
    {
        if ($operation->sourceNode === null || $operation->kind === BulkOperationKind::Power) {
            return null;
        }

        $query = (new EvacuationSource($operation->sourceNode, $operation->source_storage))->servers();
        $chosen = $items->pluck('server_id')->filter()->flip();

        return [
            'total' => (clone $query)->count(),
            'servers' => array_values($query->orderBy('hostname')->limit(BulkOperation::MAX_SERVERS)->get(['id', 'uuid', 'hostname', 'vmid'])
                ->map(fn (Server $server) => ['uuid' => $server->uuid, 'hostname' => $server->hostname, 'vmid' => $server->vmid, 'included' => $chosen->has($server->id)])
                ->all()),
        ];
    }
}
