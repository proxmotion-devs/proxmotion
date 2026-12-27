<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Servers\GuestScripts;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TaskIndexRequest;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Pipelines\MoveDiskPipeline;
use App\Provisioning\Pipelines\MoveServerPipeline;
use App\Provisioning\TaskFailer;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TaskController extends Controller
{
    /**
     * End a stuck task (queued, or running past its time limit) as failed, so
     * the server takes operations again. Proxmox is not touched.
     */
    private const int PER_PAGE = 25;

    /** Every task the administrator may see, with filters; the steps are on the server page. */
    public function index(TaskIndexRequest $request, TaskFailer $failer): Response
    {
        $filters = $request->filters();
        $server = $filters['server'] === null ? null : Server::query()->inScope()->where('uuid', $filters['server'])->first(['uuid', 'hostname']);

        return Inertia::render('admin/tasks/Index', [
            'tasks' => $request->tasks()
                ->with(['server', 'server.cluster:id,uuid,name', 'move'])
                ->paginate(self::PER_PAGE)->withQueryString()
                ->through(fn (Task $task): array => $this->present($task, $failer)),
            'filters' => $filters,
            'server' => $server === null ? null : ['uuid' => $server->uuid, 'hostname' => $server->hostname],
            'clusters' => Cluster::query()->inScope()->orderBy('name')->get(['uuid', 'name'])
                ->map(fn (Cluster $cluster): array => ['value' => $cluster->uuid, 'label' => $cluster->name]),
            'types' => array_column(TaskType::cases(), 'value'),
            'periods' => TaskIndexRequest::PERIODS,
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Task $task, TaskFailer $failer): array
    {
        return [
            'uuid' => $task->uuid,
            'type' => $task->type,
            'status' => $task->status,
            'steps' => $task->steps,
            'planned_steps' => [],
            'estimate' => null,
            'error' => $task->error,
            'details' => $task->details === null ? null : Arr::except($task->details, 'before'),
            'created_at' => $task->created_at?->toIso8601String(),
            'started_at' => $task->started_at?->toIso8601String(),
            'finished_at' => $task->finished_at?->toIso8601String(),
            'can_fail' => $failer->canAbandon($task),
            'can_cancel' => $failer->canCancel($task),
            'server' => [
                'uuid' => $task->server->uuid,
                'hostname' => $task->server->hostname,
                'vmid' => $task->server->vmid,
                'cluster' => $task->server->cluster->name,
            ],
        ];
    }

    public function fail(Request $request, Task $task, #[CurrentUser] User $admin, TaskFailer $failer, MoveServerPipeline $moves, MoveDiskPipeline $diskMoves): RedirectResponse
    {
        // A move whose copy Proxmox may still be making: a failed move gives its
        // target VMID and addresses back, so the copy is stopped (or found
        // finished) first, as at the move's deadline (docs/adr/0037 §7). The
        // stop runs in the queue; this request only asks Proxmox once.
        if ($task->type === TaskType::Move && $task->stage === 'migrate' && $task->stageValue('upid') !== null && $failer->canAbandon($task)) {
            try {
                $moves->checkBeforeAbandoning($task);
            } catch (ProxmoxException) {
            }

            if ($task->refresh()->stageValue('upid') !== null) {
                $this->toast('error', 'Proxmox may still be copying this server. The panel is stopping the copy; try again in a few minutes.');

                return back();
            }
        }

        // A disk move Proxmox still runs would go on changing the VM's disks after the
        // server takes other operations again: it is stopped in the queue first.
        if ($task->type === TaskType::MoveDisk && $failer->canAbandon($task) && $diskMoves->stillRunning($task)) {
            $this->toast('error', 'Proxmox may still be moving this server\'s disks. The panel is stopping the move; try again in a few minutes.');

            return back();
        }

        // Checked again under a row lock: a task that has just finished keeps its outcome.
        $status = DB::transaction(function () use ($task, $failer): ?string {
            // Match the server-before-task lock order used by TaskRunner.
            $task->server()->lockForUpdate()->firstOrFail();
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->first();

            if ($locked === null || ! $failer->canAbandon($locked)) {
                return null;
            }

            $status = $locked->status->value;
            $failer->fail($locked, 'Marked as failed by an administrator.');

            return $status;
        });

        if ($status === null) {
            $this->toast('error', 'This task can no longer be marked as failed.');

            return back();
        }

        AuditLog::record('task.marked_failed', $admin, $task->server, [
            'task' => $task->uuid,
            'type' => $task->type->value,
            'status' => $status,
        ], $request->ip());

        $this->toast('success', 'The task is marked as failed.');

        return back();
    }

    /**
     * Cancel an administrator's run of a script or a backup: the task fails
     * at once and the server takes operations again; the job running a
     * script stops it inside the server within a few seconds (GuestScripts),
     * a backup is stopped in Proxmox (docs/adr/0051 §4).
     */
    public function cancel(Request $request, Task $task, #[CurrentUser] User $admin, TaskFailer $failer): RedirectResponse
    {
        $status = $task->status->value;

        if (! $failer->canCancel($task) || ! $failer->cancel($task, GuestScripts::CANCELLED)) {
            $this->toast('error', 'This task can no longer be cancelled.');

            return back();
        }

        AuditLog::record('task.cancelled', $admin, $task->server, [
            'task' => $task->uuid,
            'type' => $task->type->value,
            'status' => $status,
        ], $request->ip());

        $this->toast('success', $task->type === TaskType::CreateBackup
            ? 'The backup was cancelled and is being stopped in Proxmox.'
            : 'The script was cancelled and is being stopped inside the server.');

        return back();
    }
}
