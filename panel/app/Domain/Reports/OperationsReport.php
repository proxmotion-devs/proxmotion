<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Enums\AppInstallationStatus;
use App\Enums\BackupKind;
use App\Enums\ServerMoveKind;
use App\Enums\ServerMoveStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AppInstallation;
use App\Models\AppRecipe;
use App\Models\Backup;
use App\Models\ServerMove;
use App\Models\Task;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Tasks and app installations started in the last days: how many of each
 * kind succeeded and failed, how long successful tasks took, and the
 * failed tasks with their errors; the work per day or week, moves, and the
 * backups kept now.
 */
final class OperationsReport implements Report
{
    private const array DAYS = [7, 30, 90, 365];

    private const int DEFAULT_DAYS = 30;

    public function rules(): array
    {
        return ['days' => ['nullable', 'integer', Rule::in(self::DAYS)]];
    }

    public function filters(array $input): array
    {
        return ['days' => isset($input['days']) ? (int) $input['days'] : self::DEFAULT_DAYS];
    }

    public function filterOptions(): array
    {
        return [
            'days' => [
                'label' => __('Period'),
                'all' => null,
                'options' => array_map(fn (int $days) => ['value' => $days, 'label' => __('Last :days days', ['days' => (string) $days])], self::DAYS),
            ],
        ];
    }

    public function tables(array $filters): array
    {
        $since = now()->subDays((int) $filters['days']);

        return [
            $this->taskTypes($since),
            $this->trend($since, (int) $filters['days']),
            $this->moves($since),
            $this->backups(),
            $this->failedTasks($since),
            $this->apps($since),
        ];
    }

    private function taskTypes(CarbonInterface $since): ReportTable
    {
        $counts = Task::query()->inScope()->where('created_at', '>=', $since)
            ->groupBy('type', 'status')
            ->selectRaw('type, status, count(*) as tasks')
            ->toBase()
            ->get();

        /** @var array<string, list<int>> $durations */
        $durations = [];

        foreach (Task::query()->inScope()->where('created_at', '>=', $since)->where('status', TaskStatus::Succeeded)
            ->whereNotNull('started_at')->whereNotNull('finished_at')
            ->select(['type', 'started_at', 'finished_at'])
            ->toBase()
            ->cursor() as $task) {
            $durations[(string) $task->type][] = max(
                0,
                self::time((string) $task->finished_at)
                    - self::time((string) $task->started_at),
            );
        }

        $rows = [];

        foreach ($counts as $count) {
            $type = (string) $count->type;
            $rows[$type] ??= ['type' => $type, 'tasks' => 0, 'succeeded' => 0, 'failed' => 0, 'open' => 0];
            $rows[$type]['tasks'] += (int) $count->tasks;
            $column = match (TaskStatus::from((string) $count->status)) {
                TaskStatus::Succeeded => 'succeeded',
                TaskStatus::Failed => 'failed',
                TaskStatus::Queued, TaskStatus::Running => 'open',
            };
            $rows[$type][$column] += (int) $count->tasks;
        }

        $rows = array_map(fn (array $row) => [
            ...$row,
            'failure_percent' => Reports::percent($row['failed'], $row['succeeded'] + $row['failed']),
            'median_seconds' => Reports::median($durations[$row['type']] ?? []),
        ], array_values($rows));
        usort($rows, fn (array $a, array $b) => [$b['tasks'], $a['type']] <=> [$a['tasks'], $b['type']]);

        $succeeded = Reports::sum($rows, 'succeeded');
        $failed = Reports::sum($rows, 'failed');

        return new ReportTable(
            'task_types',
            __('Tasks by type'),
            __('Failure rate counts finished tasks only. Duration is the median of successful tasks, from start to finish.'),
            [
                new ReportColumn('type', __('Task'), 'task_type'),
                new ReportColumn('tasks', __('Tasks'), 'number'),
                new ReportColumn('succeeded', __('Succeeded'), 'number'),
                new ReportColumn('failed', __('Failed'), 'number'),
                new ReportColumn('open', __('Queued or running'), 'number'),
                new ReportColumn('failure_percent', __('Failure rate'), 'percent'),
                new ReportColumn('median_seconds', __('Median duration'), 'duration'),
            ],
            $rows,
            $rows === [] ? null : [
                'type' => __('Total'),
                'tasks' => Reports::sum($rows, 'tasks'),
                'succeeded' => $succeeded,
                'failed' => $failed,
                'open' => Reports::sum($rows, 'open'),
                'failure_percent' => Reports::percent($failed, ($succeeded ?? 0) + ($failed ?? 0)),
            ],
        );
    }

    /** Finished work per day, or per week (from its Monday) for longer periods. */
    private function trend(CarbonInterface $since, int $days): ReportTable
    {
        $weekly = $days > 30;
        $period = fn (CarbonInterface $time): string => ($weekly ? PanelTime::local($time)->startOfWeek(CarbonInterface::MONDAY) : PanelTime::local($time))->format('Y-m-d');
        $empty = ['created' => 0, 'create_failed' => 0, 'reinstalled' => 0, 'moved' => 0, 'backups' => 0, 'terminated' => 0, 'failed' => 0];
        $rows = [];
        $periods = [];

        for ($day = PanelTime::local($since)->startOfDay(), $end = PanelTime::local(now()); $day <= $end; $day = $day->addDay()) {
            $rows[$period($day)] ??= ['period' => $period($day), ...$empty];
        }

        foreach (Task::query()->inScope()->where('created_at', '>=', $since)->whereIn('status', [TaskStatus::Succeeded, TaskStatus::Failed])
            ->select(['type', 'status', 'created_at'])->toBase()->cursor() as $task) {
            // Tens of thousands of tasks share a few thousand quarters of an hour, the finest offset of a time zone.
            $quarter = intdiv(self::time((string) $task->created_at), 900);
            $key = $periods[$quarter] ??= $period(CarbonImmutable::createFromTimestampUTC($quarter * 900));
            $failed = $task->status === TaskStatus::Failed->value;
            $column = match (TaskType::tryFrom((string) $task->type)) {
                TaskType::Create => $failed ? 'create_failed' : 'created',
                TaskType::Reinstall => $failed ? null : 'reinstalled',
                TaskType::Move => $failed ? null : 'moved',
                TaskType::CreateBackup => $failed ? null : 'backups',
                TaskType::Terminate => $failed ? null : 'terminated',
                default => null,
            };

            if (! isset($rows[$key])) {
                continue;
            }

            if ($column !== null) {
                $rows[$key][$column]++;
            }

            $rows[$key]['failed'] += $failed ? 1 : 0;
        }

        $rows = array_values($rows);

        return new ReportTable(
            'trend',
            $weekly ? __('Per week') : __('Per day'),
            $weekly ? __('Finished tasks by the week they were started in, from its Monday.') : __('Finished tasks by the day they were started on.'),
            [
                new ReportColumn('period', $weekly ? __('Week from') : __('Day')),
                new ReportColumn('created', __('Servers created'), 'number'),
                new ReportColumn('create_failed', __('Creations failed'), 'number'),
                new ReportColumn('reinstalled', __('Reinstalled'), 'number'),
                new ReportColumn('moved', __('Moved'), 'number'),
                new ReportColumn('backups', __('Backups'), 'number'),
                new ReportColumn('terminated', __('Deleted'), 'number'),
                new ReportColumn('failed', __('Failed tasks'), 'number'),
            ],
            $rows,
            ['period' => __('Total'), ...array_map(fn (string $key) => Reports::sum($rows, $key), array_combine(array_keys($empty), array_keys($empty)))],
        );
    }

    private function moves(CarbonInterface $since): ReportTable
    {
        $rows = [];
        /** @var array<string, list<int>> $durations */
        $durations = [];

        foreach (ServerMove::query()->inScope()->where('created_at', '>=', $since)->toBase()->select(['kind', 'status', 'created_at', 'finished_at'])->cursor() as $move) {
            $kind = (string) $move->kind;
            $rows[$kind] ??= ['kind' => match (ServerMoveKind::from($kind)) {
                ServerMoveKind::Node => __('To another node'),
                ServerMoveKind::Cluster => __('To another cluster'),
                ServerMoveKind::Location => __('To another location'),
            }, 'moves' => 0, 'succeeded' => 0, 'failed' => 0, 'open' => 0];
            $rows[$kind]['moves']++;
            $rows[$kind][match (ServerMoveStatus::from((string) $move->status)) {
                ServerMoveStatus::Succeeded => 'succeeded',
                ServerMoveStatus::Failed => 'failed',
                default => 'open',
            }]++;

            if ($move->status === ServerMoveStatus::Succeeded->value && $move->finished_at !== null) {
                $durations[$kind][] = max(0, self::time((string) $move->finished_at) - self::time((string) $move->created_at));
            }
        }

        ksort($rows);

        return new ReportTable(
            'moves',
            __('Moves'),
            __('Servers moved between nodes, clusters and locations. Duration is the median of successful moves, waiting included.'),
            [
                new ReportColumn('kind', __('Kind')),
                new ReportColumn('moves', __('Moves'), 'number'),
                new ReportColumn('succeeded', __('Succeeded'), 'number'),
                new ReportColumn('failed', __('Failed'), 'number'),
                new ReportColumn('open', __('Queued or running'), 'number'),
                new ReportColumn('median_seconds', __('Median duration'), 'duration'),
            ],
            array_map(fn (string $kind) => [...$rows[$kind], 'median_seconds' => Reports::median($durations[$kind] ?? [])], array_keys($rows)),
        );
    }

    /** The backups kept now, whatever the period: what they take on each storage. */
    private function backups(): ReportTable
    {
        $rows = [];

        $kept = Backup::query()->inScope()->join('clusters', 'clusters.id', '=', 'backups.cluster_id')
            ->groupBy('clusters.name', 'backups.storage', 'backups.kind')
            ->selectRaw('clusters.name as cluster_name, backups.storage as storage_name, backups.kind as backup_kind, count(*) as kept, count(distinct backups.server_id) as servers, coalesce(sum(backups.size_bytes), 0) as size, min(backups.created_at) as oldest')
            ->orderBy('clusters.name')->orderBy('backups.storage')->orderBy('backups.kind')
            ->toBase()->get();

        foreach ($kept as $row) {
            $rows[] = [
                'cluster' => (string) $row->cluster_name,
                'storage' => (string) $row->storage_name,
                'kind' => $row->backup_kind === BackupKind::Scheduled->value ? __('Scheduled') : __('Manual'),
                'backups' => (int) $row->kept,
                'servers' => (int) $row->servers,
                'size_mib' => intdiv((int) $row->size, 1024 ** 2),
                'oldest' => $row->oldest === null ? null : CarbonImmutable::parse((string) $row->oldest, 'UTC')->toIso8601String(),
            ];
        }

        return new ReportTable(
            'backups',
            __('Backups kept'),
            __('Every backup the panel keeps now, whatever the period above.'),
            [
                new ReportColumn('cluster', __('Cluster')),
                new ReportColumn('storage', __('Storage')),
                new ReportColumn('kind', __('Kind')),
                new ReportColumn('backups', __('Backups'), 'number'),
                new ReportColumn('servers', __('Servers'), 'number'),
                new ReportColumn('size_mib', __('Size'), 'mib'),
                new ReportColumn('oldest', __('Oldest'), 'datetime'),
            ],
            $rows,
            $rows === [] ? null : [
                'cluster' => __('Total'),
                'backups' => Reports::sum($rows, 'backups'),
                'size_mib' => Reports::sum($rows, 'size_mib'),
            ],
        );
    }

    private function failedTasks(CarbonInterface $since): ReportTable
    {
        $rows = array_values(Task::query()->inScope()->where('created_at', '>=', $since)->where('status', TaskStatus::Failed)
            ->with(['server:id,uuid,hostname', 'user:id,name', 'apiToken:id,billing_system_id', 'apiToken.billingSystem:id,name'])
            ->latest('id')
            ->limit(1000)
            ->get(['id', 'server_id', 'user_id', 'api_token_id', 'type', 'error', 'finished_at', 'updated_at'])
            ->map(fn (Task $task) => [
                'finished_at' => ($task->finished_at ?? $task->updated_at)?->toIso8601String(),
                'server' => $task->server->hostname,
                'server_uuid' => $task->server->uuid,
                'type' => $task->type->value,
                'started_by' => match (true) {
                    $task->user !== null => $task->user->name,
                    $task->apiToken !== null => __(':name (API)', ['name' => $task->apiToken->billingSystem->name]),
                    default => __('Panel'),
                },
                'error' => $task->error === null ? null : Str::limit($task->error, 500),
            ])
            ->all());

        return new ReportTable(
            'failed_tasks',
            __('Failed tasks'),
            __('Newest first. Started by the panel means a scheduled check or an automatic action.'),
            [
                new ReportColumn('finished_at', __('Failed at'), 'datetime'),
                new ReportColumn('server', __('Server'), 'server'),
                new ReportColumn('type', __('Task'), 'task_type'),
                new ReportColumn('started_by', __('Started by')),
                new ReportColumn('error', __('Error')),
            ],
            $rows,
        );
    }

    private function apps(CarbonInterface $since): ReportTable
    {
        $counts = AppInstallation::query()->inScope()->where('created_at', '>=', $since)->where('is_trial', false)
            ->groupBy('app_recipe_id', 'status')
            ->selectRaw('app_recipe_id, status, count(*) as installations')
            ->toBase()
            ->get();
        $names = AppRecipe::query()->whereIn('id', $counts->pluck('app_recipe_id')->unique())->pluck('name', 'id');

        $rows = [];

        foreach ($counts as $count) {
            $id = (int) $count->app_recipe_id;
            $rows[$id] ??= ['app' => (string) ($names[$id] ?? $id), 'installations' => 0, 'installed' => 0, 'failed' => 0, 'other' => 0];
            $rows[$id]['installations'] += (int) $count->installations;
            $column = match (AppInstallationStatus::from((string) $count->status)) {
                AppInstallationStatus::Installed => 'installed',
                AppInstallationStatus::Failed => 'failed',
                default => 'other',
            };
            $rows[$id][$column] += (int) $count->installations;
        }

        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => [$b['installations'], $a['app']] <=> [$a['installations'], $b['app']]);

        return new ReportTable(
            'apps',
            __('App installations'),
            __('Installations started in the period by their status now. Other: still running, being uninstalled or upgraded, or removed. Trials are left out.'),
            [
                new ReportColumn('app', __('App')),
                new ReportColumn('installations', __('Installations'), 'number'),
                new ReportColumn('installed', __('Installed'), 'number'),
                new ReportColumn('failed', __('Failed'), 'number'),
                new ReportColumn('other', __('Other'), 'number'),
            ],
            $rows,
            $rows === [] ? null : [
                'app' => __('Total'),
                'installations' => Reports::sum($rows, 'installations'),
                'installed' => Reports::sum($rows, 'installed'),
                'failed' => Reports::sum($rows, 'failed'),
                'other' => Reports::sum($rows, 'other'),
            ],
        );
    }

    /** The Unix time of a stored time (UTC), without a Carbon object for every task of a year. */
    private static function time(string $stored): int
    {
        return (int) strtotime($stored.' UTC');
    }
}
