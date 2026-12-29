<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\PanelBackups\PanelBackups;
use App\Domain\Settings\PanelSettings;
use App\Enums\BackupKind;
use App\Enums\BackupSchedule;
use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\PanelBackup;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The page *Backup jobs* (docs/adr/0111): the jobs of Proxmox as the last sync read them,
 * and next to them what the panel schedules itself. Read from the panel's database only.
 */
final readonly class BackupJobOverview
{
    private const int PER_PAGE = 25;

    public function __construct(private PanelBackups $panelBackups) {}

    /**
     * @param  array{kind: string|null, state: string}  $filters
     * @return array<string, mixed>
     */
    public function page(array $filters, User $user): array
    {
        $jobs = fn (): Builder => BackupJob::query()->inScope()->whereIn('cluster_id', Cluster::query()->select('id'));

        return [
            'jobs' => $jobs()
                ->when($filters['kind'] !== null, fn (Builder $query) => $query->where('kind', $filters['kind']))
                ->when($filters['state'] === 'attention', fn (Builder $query) => $query->needsAttention())
                ->with(['cluster:id,uuid,name', 'node:id,uuid,name'])
                ->orderBy('cluster_id')->orderBy('kind')->orderBy('external_id')
                ->paginate(self::PER_PAGE)->withQueryString()
                ->through(self::row(...)),
            'counts' => [
                'all' => $jobs()->count(),
                'attention' => $jobs()->needsAttention()->count(),
                BackupJob::BACKUP => $jobs()->where('kind', BackupJob::BACKUP)->count(),
                BackupJob::REPLICATION => $jobs()->where('kind', BackupJob::REPLICATION)->count(),
            ],
            'filters' => $filters,
            'servers' => $user->hasPermission(Permission::ServersView) ? $this->servers() : null,
            'panel' => $user->hasPermission(Permission::PanelBackupsView) ? $this->panel() : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function row(BackupJob $job): array
    {
        $archives = $job->archives;

        return [
            'id' => "{$job->kind}:{$job->id}",
            'kind' => $job->kind,
            'name' => $job->label(),
            'cluster' => $job->cluster->only(['uuid', 'name']),
            'node' => $job->node?->only(['uuid', 'name']),
            'target' => $job->target,
            'storage' => $job->storage,
            'mode' => $job->mode,
            'schedule' => $job->schedule,
            'enabled' => $job->enabled,
            'guests' => count($job->guests),
            'running' => $job->is_running,
            'overdue' => $job->is_overdue,
            'next_at' => $job->next_run_at?->toIso8601String(),
            'last_attempt_at' => $job->last_attempt_at?->toIso8601String(),
            'last_success_at' => $job->last_success_at?->toIso8601String(),
            'last_failure_at' => $job->last_failure_at?->toIso8601String(),
            'last_duration' => $job->last_duration,
            'last_error' => $job->last_error,
            'archives' => $archives === null || $archives['expected'] === null ? null : [
                'found' => $archives['expected'] - count($archives['missing']),
                'expected' => $archives['expected'],
                'missing' => array_slice($archives['missing'], 0, 20),
                'checked_at' => $archives['checked_at'] === null ? null : Carbon::createFromTimestamp($archives['checked_at'])->toIso8601String(),
            ],
            'health' => $job->health->value,
            'problems' => $job->health_problems ?? [],
            'checked_at' => $job->checked_at?->toIso8601String(),
        ];
    }

    /**
     * The backups the panel itself takes of its servers.
     *
     * @return array<string, mixed>
     */
    private function servers(): array
    {
        $tasks = fn (): Builder => Task::query()->inScope()->where('type', TaskType::CreateBackup)->where('input->kind', BackupKind::Scheduled->value);
        $success = $tasks()->where('status', TaskStatus::Succeeded)->latest('id')->first();
        $failure = $tasks()->where('status', TaskStatus::Failed)->latest('id')->first();
        $finished = $success !== null && ($failure === null || $success->id > $failure->id) ? $success : $failure;
        $restored = Task::query()->inScope()->where('type', TaskType::RestoreBackup)->where('status', TaskStatus::Succeeded)->latest('id')->first();

        return [
            'scheduled' => Server::query()->inScope()->where('status', ServerStatus::Active)->where('backup_slots', '>', 0)
                ->where(fn (Builder $any) => $any->where('backup_schedule', '!=', BackupSchedule::None)
                    ->orWhere(fn (Builder $inherits) => $inherits->whereNull('backup_schedule')
                        ->whereHas('package', fn (Builder $package) => $package->where('backup_schedule', '!=', BackupSchedule::None))))
                ->count(),
            'late' => BackupOverview::late(now())->count(),
            'last_attempt_at' => $tasks()->latest('id')->first()?->created_at?->toIso8601String(),
            'last_success_at' => $success?->finished_at?->toIso8601String(),
            'last_failure_at' => $failure?->finished_at?->toIso8601String(),
            'last_duration' => $finished?->started_at === null || $finished->finished_at === null ? null : (int) $finished->started_at->diffInSeconds($finished->finished_at, true),
            'last_restored_at' => $restored?->finished_at?->toIso8601String(),
        ];
    }

    /**
     * The backups of the panel's own database.
     *
     * @return array<string, mixed>
     */
    private function panel(): array
    {
        $last = PanelBackup::query()->latest('id')->first();
        $success = PanelBackup::query()->succeeded()->latest('id')->first();
        $failure = PanelBackup::query()->where('status', 'failed')->latest('id')->first();
        $finished = $success !== null && ($failure === null || $success->id > $failure->id) ? $success : $failure;
        $verified = PanelBackup::query()->whereNotNull('verified_at')->latest('verified_at')->first();
        $tested = PanelBackup::query()->whereNotNull('restore_tested_at')->latest('restore_tested_at')->first();
        $due = $this->panelBackups->due();

        return [
            'schedule' => PanelSettings::get('panel_backup_schedule'),
            'next_at' => $this->panelBackups->next()?->toIso8601String(),
            'overdue' => $due !== null && $due->addSeconds(BackupJobCollector::OVERDUE_AFTER)->isPast(),
            'last_attempt_at' => $last?->created_at?->toIso8601String(),
            'last_success_at' => $success?->finished_at?->toIso8601String(),
            'last_failure_at' => $failure?->finished_at?->toIso8601String(),
            'last_duration' => $finished?->started_at === null || $finished->finished_at === null ? null : (int) $finished->started_at->diffInSeconds($finished->finished_at, true),
            'archive' => $success?->hasFile(),
            'verified_at' => $verified?->verified_at?->toIso8601String(),
            'verify_ok' => $verified?->verify_ok,
            'restore_tested_at' => $tested?->restore_tested_at?->toIso8601String(),
            'restore_test_ok' => $tested?->restore_test_ok,
        ];
    }
}
