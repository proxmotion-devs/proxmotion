<?php

declare(strict_types=1);

namespace App\Provisioning\Bulk;

use App\Domain\Access\AccessScope;
use App\Domain\Servers\ServerPower;
use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationKind;
use App\Enums\BulkOperationStatus;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\BulkOperation;
use App\Models\BulkOperationItem;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use App\Provisioning\Moves\DiskMover;
use App\Provisioning\Moves\MoveTarget;
use App\Provisioning\Moves\ServerMover;
use App\Proxmox\Exceptions\ProxmoxException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Runs one operation on many servers, a few at a time (docs/adr/0093). Each
 * server goes through the same service as the button on its own page, with
 * the rights the administrator has at that moment; an item succeeds only
 * once the server is recorded where it should be.
 */
final readonly class BulkOperations
{
    /** How long a server busy with another task is waited for: 40 tries, 30 seconds apart. */
    private const int BUSY_ATTEMPTS = 40;

    private const int UNREACHABLE_ATTEMPTS = 4;

    private const int RETRY_SECONDS = 30;

    public function __construct(
        private BulkPlanner $planner,
        private ServerPower $power,
        private ServerMover $mover,
        private DiskMover $disks,
    ) {}

    /**
     * Record the operation with the plan of now. Servers the plan refuses
     * are kept as failed with the reason, and can be tried again.
     *
     * @param  Collection<int, Server>  $servers
     * @param  (Closure(BulkOperation): void)|null  $attach  saves what refers to a new operation together with it; throws to have none
     */
    public function submit(User $admin, string $requestUuid, BulkSpec $spec, Collection $servers, int $concurrency, ?string $ip, ?Closure $attach = null): BulkOperation
    {
        if (($existing = $this->sent($admin, $requestUuid)) !== null) {
            return $existing;
        }

        $plan = $this->planner->plan($spec, $servers);

        try {
            return DB::transaction(function () use ($admin, $requestUuid, $spec, $plan, $concurrency, $ip, $attach): BulkOperation {
                $operation = (new BulkOperation)->forceFill([
                    'user_id' => $admin->id,
                    'requester_id' => $admin->id,
                    'request_uuid' => $requestUuid,
                    'kind' => $spec->kind,
                    'status' => BulkOperationStatus::Running,
                    'options' => array_filter([
                        'action' => $spec->action?->value,
                        'automatic' => match ($spec->kind) {
                            BulkOperationKind::Power => false,
                            BulkOperationKind::Move => $spec->target === null,
                            BulkOperationKind::MoveDisk => $spec->storage === null,
                        },
                        'routed_confirmed' => $spec->routedConfirmed,
                    ]),
                    'concurrency' => max(1, min(BulkOperation::MAX_CONCURRENCY, $concurrency)),
                    'source_node_id' => $spec->sourceNode?->id,
                    'source_storage' => $spec->sourceStorage,
                    'ip_address' => $ip,
                ]);
                $operation->save();

                foreach ($plan as $index => $planned) {
                    (new BulkOperationItem)->forceFill([
                        'bulk_operation_id' => $operation->id,
                        'position' => $index + 1,
                        'server_id' => $planned->server->id,
                        'hostname' => $planned->server->hostname,
                        'status' => $planned->refusal === null ? BulkItemStatus::Pending : BulkItemStatus::Failed,
                        'target_node_id' => $planned->node->id ?? $spec->target?->id,
                        'target_storage' => $planned->storage ?? $spec->storage,
                        'error' => $planned->refusal,
                        'error_parameters' => $planned->parameters === [] ? null : $planned->parameters,
                        'finished_at' => $planned->refusal === null ? null : now(),
                    ])->save();
                }

                AuditLog::record('server.bulk_started', $admin, $operation, [
                    'kind' => $spec->kind->value,
                    'action' => $spec->action?->value,
                    'node' => $spec->sourceNode?->name,
                    'source_storage' => $spec->sourceStorage,
                    'target' => $spec->target?->name,
                    'storage' => $spec->storage,
                    'servers' => array_map(fn (PlannedItem $item) => $item->server->uuid, $plan),
                ], $ip);

                if ($attach !== null) {
                    $attach($operation);
                }

                return $operation;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same form, sent twice at once: the other request was faster.
            return $this->sent($admin, $requestUuid) ?? throw $e;
        }
    }

    /**
     * What this administrator already started with the form.
     *
     * @phpstan-impure
     */
    private function sent(User $admin, string $requestUuid): ?BulkOperation
    {
        return BulkOperation::query()->where('requester_id', $admin->id)->where('request_uuid', $requestUuid)->first();
    }

    /** See how the running servers are doing and start the next ones. */
    public function advance(BulkOperation $operation): void
    {
        Cache::lock("bulk-operation:{$operation->id}", 330)->get(function () use ($operation): void {
            $operation->refresh();

            foreach ($operation->items()->whereIn('status', BulkItemStatus::active())->with(['server', 'task'])->orderBy('position')->get() as $item) {
                $this->reconcile($operation, $item);
            }

            while ($this->startNext($operation)) {
                $operation->refresh();
            }

            // A server put back into the queue after a cancel is not started again.
            if ($operation->status === BulkOperationStatus::Cancelled) {
                $operation->items()->where('status', BulkItemStatus::Pending)->update(['status' => BulkItemStatus::Cancelled, 'finished_at' => now()]);
            }

            if ($operation->finished_at === null && ! $operation->hasOpenItems()) {
                DB::transaction(function () use ($operation): void {
                    // Looked at again under the lock of retry(): what it put back is not left behind.
                    $current = BulkOperation::query()->whereKey($operation->id)->lockForUpdate()->first();

                    if ($current !== null && $current->finished_at === null && ! $current->hasOpenItems()) {
                        $current->forceFill([
                            'finished_at' => now(),
                            'status' => $current->status === BulkOperationStatus::Cancelled ? BulkOperationStatus::Cancelled : BulkOperationStatus::Finished,
                        ])->save();
                    }
                });
            }
        });
    }

    /**
     * Pause or go on. What runs already is not stopped.
     *
     * @return bool whether anything changed
     */
    public function setPaused(BulkOperation $operation, bool $paused, User $admin, ?string $ip): bool
    {
        [$from, $to] = $paused
            ? [BulkOperationStatus::Running, BulkOperationStatus::Paused]
            : [BulkOperationStatus::Paused, BulkOperationStatus::Running];
        $changed = BulkOperation::query()->whereKey($operation->id)->where('status', $from)->update(['status' => $to]) > 0;

        if ($changed) {
            AuditLog::record($paused ? 'server.bulk_paused' : 'server.bulk_resumed', $admin, $operation, ['kind' => $operation->kind->value], $ip);
        }

        return $changed;
    }

    /**
     * Start nothing more. Servers already being worked on finish: stopping a
     * migration half way is a decision about that server, on its own page.
     */
    public function cancel(BulkOperation $operation, User $admin, ?string $ip): bool
    {
        $changed = DB::transaction(function () use ($operation): bool {
            $changed = BulkOperation::query()->whereKey($operation->id)
                ->whereIn('status', [BulkOperationStatus::Running, BulkOperationStatus::Paused])
                ->update(['status' => BulkOperationStatus::Cancelled]) > 0;

            if ($changed) {
                $operation->items()->where('status', BulkItemStatus::Pending)->update(['status' => BulkItemStatus::Cancelled, 'finished_at' => now()]);
            }

            return $changed;
        });

        if ($changed) {
            AuditLog::record('server.bulk_cancelled', $admin, $operation, ['kind' => $operation->kind->value], $ip);
        }

        return $changed;
    }

    /**
     * Try failed and cancelled servers again, all of them or one.
     *
     * @return int how many
     */
    public function retry(BulkOperation $operation, ?int $position, User $admin, ?string $ip): int
    {
        $count = DB::transaction(function () use ($operation, $position, $admin, $ip): int {
            BulkOperation::query()->whereKey($operation->id)->lockForUpdate()->first();
            $count = $operation->items()
                ->whereIn('status', [BulkItemStatus::Failed, BulkItemStatus::Cancelled])
                ->whereNotNull('server_id')
                ->when($position !== null, fn (Builder $query) => $query->where('position', $position))
                ->update(['status' => BulkItemStatus::Pending, 'attempts' => 0, 'retry_at' => null, 'error' => null, 'error_parameters' => null, 'started_at' => null, 'finished_at' => null, 'task_id' => null]);

            if ($count > 0) {
                // It goes on as the administrator who asked for it, with their rights.
                BulkOperation::query()->whereKey($operation->id)->update(['status' => BulkOperationStatus::Running, 'finished_at' => null, 'user_id' => $admin->id, 'ip_address' => $ip]);
                AuditLog::record('server.bulk_retried', $admin, $operation, ['kind' => $operation->kind->value, 'servers' => $count, 'position' => $position], $ip);
            }

            return $count;
        });

        return $count;
    }

    private function reconcile(BulkOperation $operation, BulkOperationItem $item): void
    {
        $server = $item->server;

        if ($server === null) {
            $this->fail($item, 'The server no longer exists in the panel.');

            return;
        }

        $task = $item->task ?? $this->lostTask($operation, $item, $server);

        if ($task === null) {
            // The worker stopped before it queued anything.
            $this->write($item, ['status' => BulkItemStatus::Pending, 'started_at' => null]);

            return;
        }

        if (in_array($task->status, [TaskStatus::Queued, TaskStatus::Running], true)) {
            return;
        }

        $move = $item->move;

        // Proxmox has not said yet whether it copied the VM: its place stays taken.
        if ($move !== null && $move->settling_at !== null) {
            $this->write($item, ['status' => BulkItemStatus::Settling]);

            return;
        }

        if ($move !== null && $move->canFinish()) {
            $this->fail($item, 'The server was moved but a later step failed. Try again to finish the move.');

            return;
        }

        if ($task->status === TaskStatus::Failed) {
            $this->fail($item, $task->error ?? 'The task failed.');

            return;
        }

        if (! $this->arrived($operation, $item, $server, $move)) {
            $this->fail($item, 'The task ended, but the server is not recorded where it should be. Check it on its own page.');

            return;
        }

        $this->succeed($item);
    }

    private function startNext(BulkOperation $operation): bool
    {
        if ($operation->status !== BulkOperationStatus::Running
            || $operation->items()->whereIn('status', BulkItemStatus::active())->count() >= $operation->concurrency) {
            return false;
        }

        $item = $operation->items()->where('status', BulkItemStatus::Pending)
            ->where(fn (Builder $query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->with('server')->orderBy('position')->first();

        // Claimed only while the operation goes on: it may have been paused since it was read.
        if ($item === null || BulkOperationItem::query()->whereKey($item->id)->where('status', BulkItemStatus::Pending)
            ->whereHas('operation', fn (Builder $query) => $query->where('status', BulkOperationStatus::Running))
            ->update(['status' => BulkItemStatus::Running, 'started_at' => now()]) === 0) {
            return false;
        }

        $item->refresh();
        $admin = $operation->user;
        $server = $item->server;

        if ($server === null || $server->status === ServerStatus::Terminated) {
            $this->fail($item, 'The server no longer exists in the panel.');

            return true;
        }

        $scope = $admin === null ? null : AccessScope::for($admin);

        if ($admin === null || $scope === null || ! $admin->hasPermission($operation->permission()) || ! $scope->hasNode($server->node_id)) {
            $this->fail($item, 'The administrator who started this may no longer do it for this server.');

            return true;
        }

        try {
            AccessScope::using($scope, fn () => $this->start($operation, $item, $server, $admin));
        } catch (TaskAlreadyRunning) {
            $this->later($item, self::BUSY_ATTEMPTS, 'Another task is still running for this server.');
        } catch (LockTimeoutException) {
            $this->later($item, self::BUSY_ATTEMPTS, 'Other servers of this location are being placed.');
        } catch (ProvisioningException $e) {
            $this->fail($item, $e->getMessage(), $e->replacements());
        } catch (ProxmoxException $e) {
            $this->later($item, self::UNREACHABLE_ATTEMPTS, $e->getMessage());
        }

        return true;
    }

    /**
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    private function start(BulkOperation $operation, BulkOperationItem $item, Server $server, User $admin): void
    {
        if ($operation->kind === BulkOperationKind::Power) {
            $action = $operation->powerAction() ?? throw new LogicException('A bulk power operation without its action.');
            $this->started($item, $this->power->request($server, $action, $admin, $operation->ip_address));

            return;
        }

        $unfinished = $item->move;

        // The VM is at the target already; only the steps after the copy are missing.
        if ($unfinished !== null && $unfinished->canFinish()) {
            $this->mover->finish($unfinished, $admin, $operation->ip_address);
            $this->startedMove($item, $unfinished);

            return;
        }

        // Someone moved it meanwhile, or an earlier try did; an incomplete disk move goes on.
        if ($this->arrived($operation, $item, $server, null)
            && ! ($operation->kind === BulkOperationKind::MoveDisk && DiskMover::canResume($server))) {
            $this->succeed($item);

            return;
        }

        if ($operation->kind === BulkOperationKind::MoveDisk) {
            $this->startDiskMove($operation, $item, $server, $admin);

            return;
        }

        $this->startMove($operation, $item, $server, $admin);
    }

    /**
     * @throws ProvisioningException
     * @throws ProxmoxException
     */
    private function startMove(BulkOperation $operation, BulkOperationItem $item, Server $server, User $admin): void
    {
        $automatic = (bool) ($operation->options['automatic'] ?? false);
        $routed = (bool) ($operation->options['routed_confirmed'] ?? false);
        $request = function (Node $node, ?string $storage) use ($item, $server, $admin, $operation, $routed): void {
            $move = $this->mover->request($server, new MoveTarget(node: $node, storage: $this->movedStorage($server, $node, $storage), routedConfirmed: $routed), $admin, $operation->ip_address);
            $this->write($item, ['target_node_id' => $node->id, 'target_storage' => $move->targetStorage?->name]);
            $this->startedMove($item, $move);
        };
        $target = $item->targetNode;
        $refused = null;

        // A planned node that went into maintenance meanwhile was not the administrator's own choice.
        if ($target !== null && ! ($automatic && $target->is_maintenance)) {
            try {
                $request($target, $item->target_storage);

                return;
            } catch (TaskAlreadyRunning $e) {
                throw $e;
            } catch (ProvisioningException $e) {
                if (! $automatic) {
                    throw $e;
                }

                $refused = $e;
            }
        }

        if (! $automatic) {
            throw new ProvisioningException('The chosen node no longer exists in the panel.');
        }

        // The planned node filled up or went away: the best one of now.
        $planned = $this->planner->plan(new BulkSpec(BulkOperationKind::Move, routedConfirmed: $routed, sourceNode: $operation->sourceNode), new Collection([$server]))[0];

        if ($planned->node === null || ($refused !== null && $planned->node->id === $target->id)) {
            throw $refused ?? new ProvisioningException((string) $planned->refusal, $planned->parameters);
        }

        $request($planned->node, $planned->storage);
    }

    /** @throws ProvisioningException */
    private function startDiskMove(BulkOperation $operation, BulkOperationItem $item, Server $server, User $admin): void
    {
        $automatic = (bool) ($operation->options['automatic'] ?? false);
        $storage = $this->storageOf($server, $item->target_storage);
        $refused = null;

        if ($storage !== null) {
            try {
                $this->started($item, $this->disks->move($server, $storage, $admin, $operation->ip_address));

                return;
            } catch (TaskAlreadyRunning $e) {
                throw $e;
            } catch (ProvisioningException $e) {
                $refused = $e;
            }
        }

        if (! $automatic) {
            throw $refused ?? new ProvisioningException('Its node does not have the storage :storage for VM disks.', ['storage' => (string) $item->target_storage]);
        }

        // The planned storage filled up or went away: the best one of now.
        $planned = $this->planner->plan(new BulkSpec(BulkOperationKind::MoveDisk), new Collection([$server]))[0];
        $other = $this->storageOf($server, $planned->storage);

        if ($other === null || ($refused !== null && $other->is($storage))) {
            throw $refused ?? new ProvisioningException((string) $planned->refusal, $planned->parameters);
        }

        $this->write($item, ['target_node_id' => $server->node_id, 'target_storage' => $other->name]);
        $this->started($item, $this->disks->move($server, $other, $admin, $operation->ip_address));
    }

    private function storageOf(Server $server, ?string $name): ?Storage
    {
        return $name === null ? null : Storage::query()->where('node_id', $server->node_id)->where('name', $name)->first();
    }

    /** A disk on storage both nodes share stays there, so naming another one would be refused. */
    private function movedStorage(Server $server, Node $node, ?string $storage): ?string
    {
        return $storage !== null && $node->cluster_id === $server->cluster_id && $server->storage !== null
            && $server->storage->is_shared && $server->storage->name === $storage ? null : $storage;
    }

    /** Whether the server is recorded where the operation wanted it. */
    private function arrived(BulkOperation $operation, BulkOperationItem $item, Server $server, ?ServerMove $move): bool
    {
        return match ($operation->kind) {
            BulkOperationKind::Power => true,
            BulkOperationKind::Move => $item->target_node_id !== null && $server->node_id === $item->target_node_id
                && ($move === null || $move->status === ServerMoveStatus::Succeeded),
            BulkOperationKind::MoveDisk => $item->target_storage !== null && $server->storage?->name === $item->target_storage,
        };
    }

    /** The task a worker queued just before it stopped, so nothing is started twice. */
    private function lostTask(BulkOperation $operation, BulkOperationItem $item, Server $server): ?Task
    {
        $type = match ($operation->kind) {
            BulkOperationKind::Power => $operation->powerAction()?->taskType(),
            BulkOperationKind::Move => TaskType::Move,
            BulkOperationKind::MoveDisk => TaskType::MoveDisk,
        };
        $task = $server->tasks()->where('type', $type)->where('user_id', $operation->user_id)
            ->where('created_at', '>=', $item->started_at?->startOfSecond())->latest('id')->first();

        if ($task !== null) {
            $this->write($item, ['task_id' => $task->id, 'server_move_id' => $task->server_move_id]);
            $item->load(['task', 'move']);
        }

        return $task;
    }

    private function startedMove(BulkOperationItem $item, ServerMove $move): void
    {
        $this->write($item, ['task_id' => $move->tasks()->latest('id')->value('id'), 'server_move_id' => $move->id, 'attempts' => 0]);
    }

    private function started(BulkOperationItem $item, Task $task): void
    {
        $this->write($item, ['task_id' => $task->id, 'attempts' => 0]);
    }

    private function succeed(BulkOperationItem $item): void
    {
        $this->write($item, ['status' => BulkItemStatus::Succeeded, 'finished_at' => now(), 'error' => null, 'error_parameters' => null]);
    }

    /** @param array<string, string> $parameters */
    private function fail(BulkOperationItem $item, string $error, array $parameters = []): void
    {
        $this->write($item, ['status' => BulkItemStatus::Failed, 'finished_at' => now(), 'error' => $error, 'error_parameters' => $parameters === [] ? null : $parameters]);
    }

    private function later(BulkOperationItem $item, int $attempts, string $reason): void
    {
        if ($item->attempts + 1 >= $attempts) {
            $this->fail($item, $reason);

            return;
        }

        $this->write($item, [
            'status' => BulkItemStatus::Pending,
            'attempts' => $item->attempts + 1,
            'retry_at' => now()->addSeconds(self::RETRY_SECONDS),
            'started_at' => null,
            'error' => $reason,
            'error_parameters' => null,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function write(BulkOperationItem $item, array $values): void
    {
        $item->forceFill($values)->save();
    }
}
