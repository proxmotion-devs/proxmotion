<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Access\AccessScope;
use App\Domain\Notifications\AdminNotifier;
use App\Enums\BulkOperationKind;
use App\Enums\MaintenanceWindowStatus;
use App\Enums\NodeStatus;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Enums\TaskStatus;
use App\Jobs\AdvanceBulkOperation;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\MaintenanceWindow;
use App\Models\Node;
use App\Models\ServerDrift;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Bulk\BulkOperations;
use App\Provisioning\Bulk\BulkSpec;
use App\Provisioning\Bulk\EvacuationSource;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Exceptions\ProxmoxException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Planned maintenance of a node (docs/adr/0100). While it lasts no new
 * server is placed on the node; its servers can be moved away first. The
 * panel stops no server, installs nothing and restarts no node.
 *
 * @phpstan-type Check array{key: string, state: 'ok'|'warning'|'failed', text: string, params: array<string, string>}
 */
final readonly class NodeMaintenance
{
    /** How old the last sync may be for the checks at the end. */
    private const int SYNC_MINUTES = 10;

    public function __construct(private BulkOperations $operations, private AdminNotifier $notifier) {}

    /**
     * @param  CarbonInterface|null  $startsAt  null begins at once
     *
     * @throws MaintenanceRefused
     */
    public function schedule(Node $node, User $admin, ?CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $reason, bool $evacuate, int $concurrency, bool $autoFinish, ?string $ip): MaintenanceWindow
    {
        $starts = $startsAt ?? now();

        $window = DB::transaction(function () use ($node, $admin, $starts, $endsAt, $reason, $evacuate, $concurrency, $autoFinish, $ip): MaintenanceWindow {
            Node::query()->whereKey($node->id)->lockForUpdate()->firstOrFail();
            $taken = MaintenanceWindow::query()->where('node_id', $node->id)
                ->whereIn('status', MaintenanceWindowStatus::open())
                ->where('starts_at', '<', $endsAt->toImmutable()->utc())
                // One that is still going on past its end blocks until somebody ends it.
                ->where(fn ($query) => $query->where('ends_at', '>', $starts->toImmutable()->utc())->orWhere('status', MaintenanceWindowStatus::Active))
                ->exists();

            if ($taken) {
                throw new MaintenanceRefused('This node already has a maintenance window at that time.');
            }

            $window = (new MaintenanceWindow)->forceFill([
                'node_id' => $node->id,
                'user_id' => $admin->id,
                'status' => MaintenanceWindowStatus::Scheduled,
                'reason' => $reason,
                'starts_at' => $starts->toImmutable()->utc(),
                'ends_at' => $endsAt->toImmutable()->utc(),
                'evacuate' => $evacuate,
                'concurrency' => max(1, min(BulkOperation::MAX_CONCURRENCY, $concurrency)),
                'auto_finish' => $autoFinish,
            ]);
            $window->save();
            AuditLog::record('node.maintenance_scheduled', $admin, $node, [
                'node' => $node->name,
                'starts_at' => $window->starts_at->toIso8601String(),
                'ends_at' => $window->ends_at->toIso8601String(),
                'reason' => $reason,
                'evacuate' => $evacuate,
            ], $ip);

            return $window;
        });

        if ($startsAt === null) {
            $this->advance($window);
        }

        return $window->refresh();
    }

    /** @throws MaintenanceRefused */
    public function cancel(MaintenanceWindow $window, User $admin, ?string $ip): void
    {
        if (! $this->leave($window, MaintenanceWindowStatus::Scheduled, MaintenanceWindowStatus::Cancelled, ['finished_at' => now()])) {
            throw new MaintenanceRefused('This maintenance window has begun or is over already.');
        }

        AuditLog::record('node.maintenance_cancelled', $admin, $window->node, ['node' => $window->node->name], $ip);
    }

    /**
     * End it: the node takes new servers again, unless it was in
     * maintenance before.
     *
     * @param  bool  $despiteFailures  end it although a check failed
     *
     * @throws MaintenanceRefused
     */
    public function finish(MaintenanceWindow $window, ?User $admin, bool $despiteFailures, ?string $ip = null): void
    {
        $this->refuseWhileEvacuating($window);

        $checks = $this->checks($window);
        $failed = array_values(array_filter($checks, fn (array $check): bool => $check['state'] === 'failed'));

        // Without an administrator to look at them, a warning is not left to chance either.
        $open = $admin === null ? array_filter($checks, fn (array $check): bool => $check['state'] !== 'ok') : $failed;

        if ($open !== [] && ! $despiteFailures) {
            throw new MaintenanceRefused('A check failed. Look at the checks, or end the maintenance anyway.');
        }

        $left = DB::transaction(function () use ($window, $checks): bool {
            // An evacuation planned meanwhile is attached to the window under this lock (evacuate()).
            $node = Node::withTrashed()->whereKey($window->node_id)->lockForUpdate()->firstOrFail();
            $this->refuseWhileEvacuating(MaintenanceWindow::query()->whereKey($window->id)->lockForUpdate()->firstOrFail());
            $left = $this->leave($window, MaintenanceWindowStatus::Active, MaintenanceWindowStatus::Finished, ['finished_at' => now(), 'checks' => json_encode($checks)]);

            // Together: the next window remembers how it found the node.
            // Also of a node removed meanwhile, which a sync may bring back.
            if ($left && ! $window->was_maintenance) {
                $node->update(['is_maintenance' => false]);
            }

            return $left;
        });

        if (! $left) {
            throw new MaintenanceRefused('This maintenance window is not going on.');
        }

        AuditLog::record('node.maintenance_finished', $admin, $window->node, [
            'node' => $window->node->name,
            'failed_checks' => array_column($failed, 'key'),
        ], $ip);
        $this->notifier->maintenanceFinished($window->refresh(), count($failed));
    }

    /** @throws MaintenanceRefused */
    private function refuseWhileEvacuating(MaintenanceWindow $window): void
    {
        if ($this->evacuating($window)) {
            throw new MaintenanceRefused('Servers are still being moved off this node. Wait for them or cancel the operation first.');
        }
    }

    /** Called every minute for each window that is not over. */
    public function advance(MaintenanceWindow $window): void
    {
        $window->refresh();

        if ($window->status === MaintenanceWindowStatus::Scheduled && $window->starts_at->lte(now())) {
            $this->start($window);
        }

        if ($window->status !== MaintenanceWindowStatus::Active) {
            return;
        }

        if ($window->evacuate && $window->bulk_operation_id === null && $window->note === null) {
            $this->evacuate($window);
        }

        if ($window->ends_at->lte(now())) {
            $this->end($window);
        }
    }

    public function evacuating(MaintenanceWindow $window): bool
    {
        return $window->bulkOperation !== null && $window->bulkOperation->finished_at === null;
    }

    /**
     * Whether the node is as it was before, from what the last sync read.
     *
     * @return list<Check>
     */
    public function checks(MaintenanceWindow $window): array
    {
        $node = $window->node;
        $cluster = $node->cluster;
        $synced = $cluster->last_synced_at;
        $fresh = $synced !== null && $window->started_at !== null && $synced->gte($window->started_at)
            && $synced->gte(now()->subMinutes(self::SYNC_MINUTES)) && $cluster->last_sync_error === null;
        $online = $node->status === NodeStatus::Online && ! $node->trashed();
        $storages = Storage::query()->where('node_id', $node->id)->get()->keyBy('name');
        $before = $window->before ?? ['storages' => [], 'bridges' => []];
        $lost = array_values(array_filter($before['storages'], fn (string $name): bool => ! ($storages->get($name)->is_available ?? false)));
        $critical = $storages->filter(fn (Storage $storage): bool => $storage->is_available && $storage->health === StorageHealth::Critical)->keys()->all();
        $bridges = $node->bridges()->where('is_active', true)->pluck('name')->all();
        $down = array_values(array_diff($before['bridges'], $bridges));
        // A reading that failed leaves the bridges as they were before.
        $bridgesRead = $before['bridges'] === [] || ($window->started_at !== null && $node->bridges_read_at?->gte($window->started_at) === true);
        $kernel = NodeSystemReader::describe($node)['newer_kernel'];
        $tasks = Task::query()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->whereHas('server', fn ($query) => $query->where('node_id', $node->id))->count();
        $drifts = ServerDrift::query()->visible()->whereHas('server', fn ($query) => $query->where('node_id', $node->id))->count();

        return [
            $fresh
                ? self::check('sync', 'ok', 'The panel has read the cluster within the last minutes.')
                : self::check('sync', 'failed', 'The panel has not read the cluster since the maintenance began, or not within the last :minutes minutes. Start a sync.', ['minutes' => (string) self::SYNC_MINUTES]),
            $online
                ? self::check('node', 'ok', 'The node is online.')
                : self::check('node', 'failed', 'Proxmox does not report the node as online.'),
            $lost === []
                ? self::check('storages', 'ok', 'Every storage that was available before is available.')
                : self::check('storages', 'failed', 'Storages that are no longer available: :names', ['names' => implode(', ', $lost)]),
            $critical === []
                ? self::check('health', 'ok', 'No storage is in a critical state.')
                : self::check('health', 'failed', 'Storages in a critical state: :names', ['names' => implode(', ', $critical)]),
            $down === [] && ! $bridgesRead
                ? self::check('bridges', 'failed', 'The network bridges could not be read since the maintenance began. Start a sync.')
                : ($down === []
                ? self::check('bridges', 'ok', 'Every network bridge that was active before is active.')
                : self::check('bridges', 'failed', 'Network bridges that are no longer active: :names', ['names' => implode(', ', $down)])),
            $kernel === null
                ? self::check('kernel', 'ok', 'No newer kernel waits for a restart.')
                : self::check('kernel', 'warning', 'The newer kernel :kernel waits for a restart.', ['kernel' => (string) $kernel]),
            $tasks === 0
                ? self::check('tasks', 'ok', 'No task of the panel runs on this node.')
                : self::check('tasks', 'warning', 'Tasks of the panel still running on this node: :count', ['count' => (string) $tasks]),
            $drifts === 0
                ? self::check('drift', 'ok', 'The servers on this node are as the panel expects them.')
                : self::check('drift', 'warning', 'Differences between the panel and Proxmox on this node: :count', ['count' => (string) $drifts]),
        ];
    }

    private function start(MaintenanceWindow $window): void
    {
        $node = Node::query()->find($window->node_id);
        $refusal = match (true) {
            $node === null => 'The node was removed from the panel.',
            // Nobody is told to begin when it should be over.
            $window->ends_at->lte(now()) => 'The panel was not running during this window.',
            default => null,
        };

        if ($node === null || $refusal !== null) {
            if ($this->leave($window, MaintenanceWindowStatus::Scheduled, MaintenanceWindowStatus::Cancelled, ['finished_at' => now(), 'note' => json_encode(['key' => $refusal])])) {
                AuditLog::record('node.maintenance_missed', null, $window->node, ['node' => $window->node->name]);
                $this->notifier->maintenanceMissed($window->refresh());
            }

            return;
        }

        $begun = DB::transaction(function () use ($window, $node): bool {
            $node = Node::query()->whereKey($node->id)->lockForUpdate()->firstOrFail();

            // The one before it is still going on.
            if (MaintenanceWindow::query()->where('node_id', $node->id)->where('status', MaintenanceWindowStatus::Active)->exists()) {
                return false;
            }

            $begun = $this->leave($window, MaintenanceWindowStatus::Scheduled, MaintenanceWindowStatus::Active, [
                'started_at' => now(),
                'was_maintenance' => $node->is_maintenance,
                'before' => json_encode([
                    'storages' => Storage::query()->where('node_id', $node->id)->where('is_available', true)->orderBy('name')->pluck('name')->all(),
                    'bridges' => $node->bridges()->where('is_active', true)->orderBy('name')->pluck('name')->all(),
                    'manager' => $node->system['manager'] ?? null,
                    'kernel' => $node->system['kernel'] ?? null,
                ]),
            ]);

            if ($begun) {
                $node->update(['is_maintenance' => true]);
                AuditLog::record('node.maintenance_started', $window->user, $node, ['node' => $node->name]);
            }

            return $begun;
        });

        if ($begun) {
            $this->notifier->maintenanceStarted($window->refresh());
        }
    }

    /** Move its servers away with the rights its administrator has now. */
    private function evacuate(MaintenanceWindow $window): void
    {
        $admin = $window->user;

        if ($admin === null || $admin->isDisabled() || ! $admin->hasPermission(Permission::NodesEvacuate) || ! AccessScope::for($admin)->hasNode($window->node_id)) {
            $this->note($window, 'The servers were not moved: who planned it may no longer move them.');

            return;
        }

        try {
            $operation = AccessScope::using(AccessScope::for($admin), function () use ($window, $admin): ?BulkOperation {
                $servers = (new EvacuationSource($window->node))->servers()->orderBy('hostname')->orderBy('id')->limit(BulkOperation::MAX_SERVERS)->get();

                // The window's own identifier: a second try finds the operation of the first.
                return $servers->isEmpty() ? null : $this->operations->submit($admin, $window->uuid, new BulkSpec(BulkOperationKind::Move, sourceNode: $window->node), $servers, $window->concurrency, null, function (BulkOperation $operation) use ($window): void {
                    // Planning took a while: nothing is moved for a window that was ended meanwhile.
                    if (MaintenanceWindow::query()->whereKey($window->id)->where('status', MaintenanceWindowStatus::Active)->update(['bulk_operation_id' => $operation->id]) === 0) {
                        throw new ProvisioningException('This maintenance window is not going on.');
                    }
                });
            });
        } catch (ProxmoxException|ProvisioningException) {
            return; // Tried again in a minute.
        }

        if ($operation === null) {
            $this->note($window, 'There was no server to move.');

            return;
        }

        $window->refresh();
        AdvanceBulkOperation::dispatch($operation->id);
    }

    private function end(MaintenanceWindow $window): void
    {
        if ($window->auto_finish) {
            try {
                $this->finish($window, null, false);

                return;
            } catch (MaintenanceRefused) {
                // Tried again every minute; who planned it is told once.
            }
        }

        if ($window->overdue_at === null && MaintenanceWindow::query()->whereKey($window->id)->where('status', MaintenanceWindowStatus::Active)->whereNull('overdue_at')->update(['overdue_at' => now()]) > 0) {
            $this->notifier->maintenanceOverdue($window->refresh());
        }
    }

    private function note(MaintenanceWindow $window, string $key): void
    {
        $window->forceFill(['note' => ['key' => $key]])->save();
    }

    /** @param array<string, mixed> $values */
    private function leave(MaintenanceWindow $window, MaintenanceWindowStatus $from, MaintenanceWindowStatus $to, array $values): bool
    {
        $changed = MaintenanceWindow::query()->whereKey($window->id)->where('status', $from)->update(['status' => $to, ...$values]) > 0;
        $window->refresh();

        return $changed;
    }

    /**
     * @param  'ok'|'warning'|'failed'  $state
     * @param  array<string, string>  $params
     * @return Check
     */
    private static function check(string $key, string $state, string $text, array $params = []): array
    {
        return ['key' => $key, 'state' => $state, 'text' => $text, 'params' => $params];
    }
}
