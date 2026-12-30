<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Access\AccessScope;
use App\Domain\Errors\ExceptionCodes;
use App\Domain\Errors\OperationErrors;
use App\Domain\Servers\PasswordGenerator;
use App\Enums\NetworkModel;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Jobs\RunServerTask;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Location;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\ProvisioningBatch;
use App\Models\ProvisioningBatchItem;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\BulkPlacementBusy;
use App\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class BulkProvisioning
{
    public const int MAX_QUANTITY = 10;

    public const string CONFIGURATION_CHANGED = 'The selected provisioning configuration changed.';

    public function __construct(
        private ServerCreator $creator,
        private PasswordGenerator $passwords,
        private TaskFailer $failer,
    ) {}

    public static function specHash(Package $package): string
    {
        return hash('sha256', json_encode(ServerSpec::fromPackage($package), JSON_THROW_ON_ERROR));
    }

    /** @param array{location: string, package?: string, os_template: string, network_model: string, spec_hash?: string, resources?: array{cpu_cores: int, memory_mib: int, disk_gib: int, ipv4_count: int, ipv6_count: int}} $configuration */
    public function submit(User $admin, string $requestUuid, array $configuration, int $quantity): ProvisioningBatch
    {
        return DB::transaction(function () use ($admin, $requestUuid, $configuration, $quantity): ProvisioningBatch {
            $batch = ProvisioningBatch::query()->createOrFirst(
                ['user_id' => $admin->id, 'request_uuid' => $requestUuid],
                ['configuration' => $configuration, 'quantity' => $quantity],
            );

            if ($batch->wasRecentlyCreated) {
                for ($position = 1; $position <= $quantity; $position++) {
                    $batch->items()->create(['position' => $position]);
                }

                AuditLog::record('server.bulk_create_requested', $admin, $batch, ['quantity' => $quantity]);
            }

            return $batch;
        });
    }

    public function advance(ProvisioningBatch $batch): void
    {
        $active = $batch->items()->whereHas('task', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running]))->with('task')->first();

        if ($active !== null) {
            // Dispatch after commit can fail between the database and Redis. The
            // queued task is durable and RunServerTask atomically claims its first run.
            $task = $active->task;

            if ($task?->status === TaskStatus::Queued && $task->created_at?->lte(now()->subMinute())
                && Cache::lock("bulk-provisioning:dispatch:{$task->id}", 60)->get()) {
                RunServerTask::dispatch($task);
            }

            $cutoff = now()->subSeconds(RunServerTask::TIMEOUT);
            $staleAt = $task !== null ? ($task->heartbeat_at ?? $task->started_at ?? $task->created_at) : null;

            if ($task?->status === TaskStatus::Running && $staleAt?->lt($cutoff)) {
                // The worker's maximum runtime has elapsed. Close the lost task
                // under the same row lock a continuation needs to renew its heartbeat.
                DB::transaction(function () use ($task, $cutoff): void {
                    // Match the server-before-task lock order used by TaskRunner.
                    $task->server()->lockForUpdate()->first();
                    $current = Task::query()->whereKey($task->id)->lockForUpdate()->first();
                    $currentStaleAt = $current !== null ? ($current->heartbeat_at ?? $current->started_at ?? $current->created_at) : null;

                    if ($current?->status === TaskStatus::Running && $currentStaleAt?->lt($cutoff)) {
                        $this->failer->fail($current, 'The installation worker stopped reporting progress.');
                    }
                });
            }

            return;
        }

        $item = $batch->items()->whereNull('server_id')->whereNull('task_id')->whereNull('error')
            ->orderBy('position')->first();

        if ($item === null || $item->retry_at?->isFuture()) {
            return;
        }

        try {
            $configuration = $batch->configuration;
            $resources = $configuration['resources'] ?? null;
            $package = $resources === null
                ? Package::query()->where('uuid', $configuration['package'] ?? null)->where('is_active', true)->first()
                : null;
            $location = Location::query()->where('uuid', $configuration['location'])->first();
            $template = OsTemplate::query()->where('uuid', $configuration['os_template'])->where('is_active', true)->first();
            $network = NetworkModel::from($configuration['network_model']);

            if ($location === null || $template === null
                || ($resources === null && ($package === null
                    || ! $package->network_models->contains($network) || ! $package->allowsOsTemplate($template)
                    || self::specHash($package) !== ($configuration['spec_hash'] ?? null)))) {
                if ($this->updatePending($item, ['error' => self::CONFIGURATION_CHANGED]) > 0) {
                    app(OperationErrors::class)->serverOrderFailed($item, self::CONFIGURATION_CHANGED);
                }

                return;
            }

            $busyClusters = Server::query()->whereIn('id', ProvisioningBatchItem::query()->select('server_id')
                ->whereHas('task', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])))
                ->distinct()->get(['cluster_id'])->map(fn (Server $server) => $server->cluster_id)->all();

            $admin = $batch->user;

            if ($admin === null || $admin->isDisabled() || ! $admin->hasPermission(Permission::ServersCreate)) {
                throw new ProvisioningException('The administrator who ordered these servers may no longer create them.');
            }

            // Placed as in their own request: only where they may (docs/adr/0067 §2.5).
            AccessScope::using(AccessScope::for($admin), fn () => $this->creator->create(new NewServer(
                location: $location,
                spec: $package !== null ? ServerSpec::fromPackage($package) : ServerSpec::fromResources($resources ?? throw new \LogicException),
                osTemplate: $template,
                networkModel: $network,
                hostname: null,
                rootPassword: $this->passwords->generate(),
                package: $package,
            ), $admin, recordTask: function (Server $server, Task $task) use ($item): void {
                if ($this->updatePending($item, ['server_id' => $server->id, 'task_id' => $task->id]) === 0) {
                    throw new BulkPlacementBusy;
                }
            }, admit: function (Cluster $cluster) use ($batch): void {
                // Serialize admission both within a batch and across batches on this cluster.
                ProvisioningBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
                Cluster::query()->whereKey($cluster->id)->lockForUpdate()->firstOrFail();

                $busy = ProvisioningBatchItem::query()
                    ->whereHas('task', fn ($query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running]))
                    ->where(fn ($query) => $query->where('provisioning_batch_id', $batch->id)
                        ->orWhereHas('server', fn ($query) => $query->where('cluster_id', $cluster->id)))
                    ->exists();

                if ($busy) {
                    throw new BulkPlacementBusy;
                }
            }, busyClusters: array_values($busyClusters)));
            app(OperationErrors::class)->serverOrdered($item);
        } catch (BulkPlacementBusy) {
            $this->updatePending($item, ['waiting_for_cluster' => true]);

            return;
        } catch (ProvisioningException $e) {
            $updated = $this->updatePending($item, [
                'waiting_for_cluster' => false,
                'error' => $e->getMessage(),
                'error_parameters' => json_encode($e->replacements(), JSON_THROW_ON_ERROR),
            ]);

            if ($updated > 0) {
                app(OperationErrors::class)->serverOrderFailed($item, __($e->getMessage(), $e->replacements(), 'en'), $e);
            }
        } catch (Throwable $e) {
            $attempts = $item->attempts + 1;
            Log::error('Bulk server reservation attempt failed.', [
                'batch' => $batch->uuid,
                'position' => $item->position,
                'attempt' => $attempts,
                'exception' => $e,
            ]);
            $updated = $this->updatePending($item, [
                'waiting_for_cluster' => false,
                'attempts' => $attempts,
                'retry_at' => now()->addSeconds(15 * $attempts),
                'error' => $attempts >= 3 ? 'Could not reserve resources after three attempts.' : null,
            ]);

            if ($updated > 0 && $attempts >= 3) {
                app(OperationErrors::class)->serverOrderFailed($item, ExceptionCodes::origin($e).': '.ExceptionCodes::message($e), $e);
            }
        }
    }

    /** @param array<string, mixed> $values */
    private function updatePending(ProvisioningBatchItem $item, array $values): int
    {
        return ProvisioningBatchItem::query()->whereKey($item->id)
            ->whereNull('server_id')->whereNull('task_id')->whereNull('error')->where('attempts', $item->attempts)->update($values);
    }
}
