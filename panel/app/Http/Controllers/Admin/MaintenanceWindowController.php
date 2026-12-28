<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Infrastructure\MaintenanceRefused;
use App\Domain\Infrastructure\NodeMaintenance;
use App\Enums\MaintenanceWindowStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MaintenanceWindowRequest;
use App\Models\BulkOperation;
use App\Models\MaintenanceWindow;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/** Planned maintenance of nodes (docs/adr/0100). */
class MaintenanceWindowController extends Controller
{
    public function index(Request $request, NodeMaintenance $maintenance): Response
    {
        $uuid = $request->validate(['node' => ['nullable', 'uuid']])['node'] ?? null;
        $node = $uuid === null ? null : Node::query()->inScope()->where('uuid', $uuid)->firstOrFail();
        $windows = fn () => MaintenanceWindow::query()->inScope()
            ->with(['node.cluster', 'user:id,name', 'bulkOperation'])
            ->when($node !== null, fn ($query) => $query->where('node_id', $node?->id));
        $open = $windows()->whereIn('status', MaintenanceWindowStatus::open())->orderBy('starts_at')->orderBy('id')->get();
        $servers = Server::query()->inScope()->occupying()->whereIn('node_id', $open->pluck('node_id'))
            ->selectRaw('node_id, count(*) as total')->groupBy('node_id')->pluck('total', 'node_id');

        return Inertia::render('admin/maintenance-windows/Index', [
            'open' => $open->map(fn (MaintenanceWindow $window): array => [
                ...self::describe($window),
                'servers' => (int) ($servers[$window->node_id] ?? 0),
                'evacuating' => $maintenance->evacuating($window),
                'checks' => $window->status === MaintenanceWindowStatus::Active ? $maintenance->checks($window) : [],
            ])->values(),
            'history' => $windows()->whereNotIn('status', MaintenanceWindowStatus::open())->latest('finished_at')->latest('id')
                ->paginate(20)->withQueryString()->through(self::describe(...)),
            'node' => $node?->only(['uuid', 'name']),
            'nodes' => self::nodes(),
            'maxConcurrency' => BulkOperation::MAX_CONCURRENCY,
        ]);
    }

    public function store(MaintenanceWindowRequest $request, NodeMaintenance $maintenance, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->attempt(function () use ($request, $maintenance, $admin): void {
            $maintenance->schedule(
                $request->node(),
                $admin,
                $request->startsAt(),
                $request->endsAt(),
                $request->filled('reason') ? $request->string('reason')->toString() : null,
                $request->boolean('evacuate'),
                $request->integer('concurrency'),
                $request->boolean('auto_finish'),
                $request->ip(),
            );
            $this->toast('success', $request->startsAt() === null ? 'Maintenance begun.' : 'Maintenance planned.');
        });
    }

    public function finish(Request $request, MaintenanceWindow $window, NodeMaintenance $maintenance, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->attempt(function () use ($request, $window, $maintenance, $admin): void {
            $maintenance->finish($window, $admin, $request->boolean('despite_failures'), $request->ip());
            $this->toast('success', 'Maintenance ended.');
        });
    }

    public function destroy(Request $request, MaintenanceWindow $window, NodeMaintenance $maintenance, #[CurrentUser] User $admin): RedirectResponse
    {
        return $this->attempt(function () use ($request, $window, $maintenance, $admin): void {
            $maintenance->cancel($window, $admin, $request->ip());
            $this->toast('success', 'Maintenance cancelled.');
        });
    }

    /** @param Closure(): void $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            $action();
        } catch (MaintenanceRefused $e) {
            return back()->withErrors(['maintenance' => __($e->getMessage())]);
        }

        return back();
    }

    /** @return Collection<int, array{uuid: string, name: string, cluster: string}> */
    private static function nodes(): Collection
    {
        return Node::query()->inScope()->with('cluster')
            ->whereHas('cluster', fn ($query) => $query->whereNull('deleted_at'))
            ->orderBy('name')->get()->toBase()
            ->map(fn (Node $node): array => ['uuid' => $node->uuid, 'name' => $node->name, 'cluster' => $node->cluster->name])
            ->values();
    }

    /** @return array<string, mixed> */
    private static function describe(MaintenanceWindow $window): array
    {
        return [
            'uuid' => $window->uuid,
            'status' => $window->status,
            'node' => ['uuid' => $window->node->trashed() ? null : $window->node->uuid, 'name' => $window->node->name, 'cluster' => $window->node->cluster->name],
            'by' => $window->user?->name,
            'reason' => $window->reason,
            'starts_at' => $window->starts_at->toIso8601String(),
            'ends_at' => $window->ends_at->toIso8601String(),
            'started_at' => $window->started_at?->toIso8601String(),
            'finished_at' => $window->finished_at?->toIso8601String(),
            'overdue' => $window->status === MaintenanceWindowStatus::Active && $window->ends_at->lte(now()),
            'evacuate' => $window->evacuate,
            'auto_finish' => $window->auto_finish,
            'operation' => $window->bulkOperation?->uuid,
            'checks' => $window->checks ?? [],
            'note' => $window->note,
        ];
    }
}
