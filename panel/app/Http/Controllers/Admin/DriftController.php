<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Servers\ServerPower;
use App\Enums\DriftType;
use App\Enums\PowerAction;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Models\ServerMove;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The drift report (ADR 0005): nothing is repaired automatically, every
 * action here is an admin's decision and is audited.
 */
class DriftController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/drifts/Index', [
            'drifts' => ServerDrift::query()->inScope()
                ->visible()
                ->with(['cluster:id,uuid,name', 'server:id,uuid,hostname,status'])
                ->latest('first_seen_at')
                ->paginate(50)
                ->through(fn (ServerDrift $drift) => self::present($drift)),
            // Ignored ones while they last, to be shown again.
            'ignored' => ServerDrift::query()->inScope()
                ->whereNull('resolved_at')
                ->whereNotNull('dismissed_at')
                ->with(['cluster:id,uuid,name', 'server:id,uuid,hostname,status'])
                ->latest('dismissed_at')
                ->limit(100)
                ->get()
                ->map(fn (ServerDrift $drift) => [...self::present($drift), 'dismissed_at' => $drift->dismissed_at?->toIso8601String()])
                ->values(),
        ]);
    }

    /**
     * Take Proxmox's values: the node a VM was moved to, or its resources.
     */
    public function accept(Request $request, ServerDrift $drift, #[CurrentUser] User $admin): RedirectResponse
    {
        $server = $drift->server;
        abort_if($server === null || $drift->resolved_at !== null, 404);

        // Under the location and server locks, as tasks and moves start under them: a move Proxmox
        // made but the panel has not recorded is finished with *Finish the move*, never here.
        $locationId = $server->location_id;
        $refused = Cache::lock("provisioning:location:{$locationId}", 30)->block(15, function () use ($server, $drift, $locationId): ?string {
            return DB::transaction(function () use ($server, $drift, $locationId): ?string {
                $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

                if ($current->location_id !== $locationId) {
                    return 'This drift cannot be applied while a move of the server is not finished.';
                }

                if ($drift->cluster_id !== $current->cluster_id) {
                    return 'This drift belongs to another cluster.';
                }

                if ($current->status === ServerStatus::Terminated || $current->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
                    return 'This drift cannot be applied while the server is terminated or has a task running.';
                }

                if (ServerMove::unsettledServerIds([$current->id]) !== []) {
                    return 'This drift cannot be applied while a move of the server is not finished.';
                }

                if ($drift->type === DriftType::NodeMismatch) {
                    $node = Node::query()->inScope()
                        ->where('cluster_id', $drift->cluster_id)
                        ->where('name', $drift->actual['node'] ?? '')
                        ->first();

                    if ($node === null) {
                        return 'The node is not known yet. Sync the cluster first.';
                    }

                    // Storage rows belong to a node, including shared storage.
                    $storageName = $current->storage?->name;
                    $storageId = $storageName === null ? null : $node->storages()->where('name', $storageName)->value('id');
                    $current->forceFill(['node_id' => $node->id, 'storage_id' => $storageId])->save();
                } elseif ($drift->type === DriftType::ResourceMismatch) {
                    $current->forceFill([
                        'cpu_cores' => self::positive($drift->actual['cpu_cores'] ?? null) ?? $current->cpu_cores,
                        'memory_mib' => self::positive($drift->actual['memory_mib'] ?? null) ?? $current->memory_mib,
                        'disk_mib' => self::positive($drift->actual['disk_mib'] ?? null) ?? $current->disk_mib,
                    ])->save();
                } else {
                    abort(422);
                }

                return null;
            });
        });

        if ($refused !== null) {
            $this->toast('error', $refused);

            return back();
        }

        $drift->resolve('accepted', $admin);
        $this->audit('drift.accepted', $drift, $admin, $request);
        $this->toast('success', 'The panel now uses the values from Proxmox.');

        return back();
    }

    /**
     * The VM is gone: put the server into error, so it can be deleted (which frees its IPs).
     */
    public function markError(Request $request, ServerDrift $drift, #[CurrentUser] User $admin): RedirectResponse
    {
        $server = $drift->server;
        abort_if($server === null || $drift->type !== DriftType::MissingVm || $drift->resolved_at !== null, 404);

        $refused = DB::transaction(function () use ($server, $drift): ?string {
            $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            if ($drift->cluster_id !== $current->cluster_id) {
                return 'This drift belongs to another cluster.';
            }

            if ($current->status === ServerStatus::Terminated || $current->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()) {
                return 'This server cannot be marked as failed while it is terminated or has a task running.';
            }

            // Its VM is at the move's target: in error, the move could never be finished.
            if (ServerMove::unsettledServerIds([$current->id]) !== []) {
                return 'This server cannot be marked as failed while a move of it is not finished.';
            }

            $current->forceFill(['status' => ServerStatus::Error])->save();

            return null;
        });

        if ($refused !== null) {
            $this->toast('error', $refused);

            return back();
        }

        $drift->resolve('marked_error', $admin);
        $this->audit('drift.marked_error', $drift, $admin, $request);
        $this->toast('success', 'The server is marked as failed. Delete it to free its IP addresses.');

        return back();
    }

    /**
     * Bring the VM back to the panel's power state: stop a suspended server's
     * VM again, or start an active server's VM. The next sync closes the drift.
     */
    public function applyPower(Request $request, ServerDrift $drift, #[CurrentUser] User $admin, TaskRunner $tasks, ServerPower $power): RedirectResponse
    {
        $server = $drift->server;
        abort_if($server === null || $drift->type !== DriftType::PowerMismatch || $drift->resolved_at !== null, 404);

        try {
            match ($server->status) {
                ServerStatus::Suspended => $tasks->start($server, TaskType::Suspend, $admin, allowedFrom: [ServerStatus::Suspended]),
                ServerStatus::Active => $power->request($server, PowerAction::Start, $admin, $request->ip()),
                default => abort(422),
            };
        } catch (ProvisioningException $e) {
            $this->toast('error', $e->getMessage(), $e->replacements());

            return back();
        }

        $this->audit('drift.power_applied', $drift, $admin, $request);
        $this->toast('info', 'The power state is being applied.');

        return back();
    }

    /**
     * Hide the drift while it lasts; it closes by itself once it is gone.
     */
    public function dismiss(Request $request, ServerDrift $drift, #[CurrentUser] User $admin): RedirectResponse
    {
        abort_if($drift->resolved_at !== null, 404);

        $drift->forceFill(['dismissed_at' => now()])->save();
        $this->audit('drift.dismissed', $drift, $admin, $request);
        $this->toast('success', 'Drift dismissed.');

        return back();
    }

    /**
     * Show an ignored drift again; it stays until it is gone or handled.
     */
    public function restore(Request $request, ServerDrift $drift, #[CurrentUser] User $admin): RedirectResponse
    {
        abort_if($drift->resolved_at !== null || $drift->dismissed_at === null, 404);

        $drift->forceFill(['dismissed_at' => null])->save();
        $this->audit('drift.restored', $drift, $admin, $request);
        $this->toast('success', 'Drift shown again.');

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(ServerDrift $drift): array
    {
        return [
            'uuid' => $drift->uuid,
            'type' => $drift->type,
            'vmid' => $drift->vmid,
            'expected' => $drift->expected,
            'actual' => $drift->actual,
            'first_seen_at' => $drift->first_seen_at->toIso8601String(),
            'last_seen_at' => $drift->last_seen_at->toIso8601String(),
            'cluster' => ['uuid' => $drift->cluster->uuid, 'name' => $drift->cluster->name],
            'server' => $drift->server !== null
                ? ['uuid' => $drift->server->uuid, 'hostname' => $drift->server->hostname, 'status' => $drift->server->status]
                : null,
        ];
    }

    private function audit(string $action, ServerDrift $drift, User $admin, Request $request): void
    {
        AuditLog::record($action, $admin, $drift->server ?? $drift, [
            'type' => $drift->type->value,
            'vmid' => $drift->vmid,
            'expected' => $drift->expected,
            'actual' => $drift->actual,
        ], $request->ip());
    }

    private static function positive(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
