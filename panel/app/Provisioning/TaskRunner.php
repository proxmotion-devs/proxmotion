<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Jobs\RunServerTask;
use App\Models\ApiToken;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Exceptions\TaskAlreadyRunning;
use Closure;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

/**
 * Creates a Task for a server operation and queues it.
 */
final class TaskRunner
{
    /**
     * @param  array<string, mixed>|(Closure(Server): array<string, mixed>)|null  $input  plain inputs, optionally reserved under the server lock
     * @param  list<ServerStatus>|null  $allowedFrom
     * @param  (Closure(Server): void)|null  $guard  throws to refuse the task
     * @param  array<string, scalar|list<string>|null>|null  $before  TaskDetails::snapshot() of before the caller wrote the server
     *
     * @throws TaskAlreadyRunning when another task is still running for the server
     */
    public function start(Server $server, TaskType $type, User|ApiToken|null $actor = null, #[SensitiveParameter] ?string $secret = null, array|Closure|null $input = null, ?array $allowedFrom = null, bool $dispatch = true, ?Closure $guard = null, ?array $before = null): Task
    {
        return DB::transaction(function () use ($server, $type, $actor, $secret, $input, $allowedFrom, $dispatch, $guard, $before): Task {
            // Serialize task creation even when the server has no task rows yet.
            $current = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();

            if ($allowedFrom !== null && ! in_array($current->status, $allowedFrom, true)) {
                throw ProvisioningException::notWhile($current);
            }

            // Before the guard, which may write the server (a reinstall's new system).
            $before ??= TaskDetails::snapshot($current);

            // A caller's own check (free slots, …) under the server's lock, so a task
            // that finished in the meantime is counted.
            if ($guard !== null) {
                $guard($current);
            }

            $running = $current->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->lockForUpdate()->first(['id']);

            if ($running !== null) {
                throw new TaskAlreadyRunning;
            }

            $values = $input instanceof Closure ? $input($current) : $input;
            $task = $this->queue($current, $type, $actor, $secret, $values, $dispatch, $before);

            if ($current->wasChanged('status')) {
                $server->setAttribute('status', $current->status)->syncOriginalAttribute('status');
            }

            return $task;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @param  array<string, scalar|list<string>|null>  $before
     */
    private function queue(Server $server, TaskType $type, User|ApiToken|null $actor, #[SensitiveParameter] ?string $secret, ?array $input, bool $dispatch, array $before): Task
    {
        if ($server->guest_type === GuestType::Lxc && ($actor instanceof ApiToken || ! in_array($type, [
            TaskType::Create, TaskType::Start, TaskType::Shutdown, TaskType::Stop, TaskType::Reboot, TaskType::Terminate, TaskType::Reinstall,
        ], true) || ($input['fresh'] ?? false)
            || ($type === TaskType::Reinstall && (! is_string($input['lxc_reinstall'] ?? null) || $secret === null)))) {
            throw new ProvisioningException('This operation is unavailable for the LXC pilot.');
        }

        // Proxmox already moved the VM but the panel never recorded it at the
        // target: it still points at the source, where the VM is gone. Anything
        // but finishing the move would act on the wrong cluster (a terminate
        // would leave the moved VM running, a reinstall would create a second one).
        if ($type !== TaskType::Move && ServerMove::query()
            ->where('server_id', $server->id)
            ->whereNotNull('migrated_at')
            ->whereNull('recorded_at')
            ->exists()) {
            throw new ProvisioningException('The server was moved but the move is not finished. Finish the move first.');
        }

        // A failed move's copy may still be running in Proxmox: nothing may act on the VM
        // until StopMoveMigration knows where it is.
        if (ServerMove::query()->where('server_id', $server->id)->whereNotNull('settling_at')->exists()) {
            throw new ProvisioningException('The panel is still finding out whether Proxmox moved this server for a failed move. Try again in a few minutes.');
        }

        // A failed LXC reinstall keeps its password for a retry, which copies only the
        // latest task's (ServerController::retry()): once another task starts, no earlier
        // one is read again, so none keeps a password.
        $server->tasks()->whereNotNull('secret')->update(['secret' => null]);

        $task = new Task;
        $task->forceFill([
            'server_id' => $server->id,
            // Where it runs, kept when the server moves later (the dashboard's tasks).
            'node_id' => $server->node_id,
            'user_id' => $actor instanceof User ? $actor->id : null,
            'api_token_id' => $actor instanceof ApiToken ? $actor->id : null,
            // What it installs, for time estimates of later runs (TaskEstimates).
            'os_template_id' => $type->installsSystem() ? $server->os_template_id : null,
            'type' => $type,
            'status' => TaskStatus::Queued,
            'steps' => [],
            'dispatch_due_at' => $dispatch ? now() : null,
            'secret' => $secret,
            'input' => $input,
            'details' => TaskDetails::begin($server, $type, $actor, $before, $input),
        ])->save();

        $status = match ($type) {
            TaskType::Create => ServerStatus::Pending,
            TaskType::Terminate => ServerStatus::Terminating,
            TaskType::Reinstall => ServerStatus::Reinstalling,
            default => null,
        };

        if ($status !== null) {
            $server->forceFill(['status' => $status])->save();
        }

        if ($dispatch) {
            // Inside a transaction, a worker must not pick the task up before the data it needs is committed.
            DB::afterCommit(fn () => self::publish($task));
        }

        return $task;
    }

    /** Hand a saved task to a worker. */
    public static function publish(Task $task): void
    {
        try {
            RunServerTask::dispatch($task);
        } catch (Throwable $e) {
            // The task is saved and tasks:redispatch queues it again. An error here would
            // tell a billing system to send its request a second time.
            report($e);
        }
    }
}
