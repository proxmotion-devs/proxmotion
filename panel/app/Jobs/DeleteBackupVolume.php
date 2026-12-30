<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Settings\PanelSettings;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Pipelines\DeleteBackupPipeline;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes one backup of a terminated server from its storage
 * (docs/adr/0051 §4), queued by TerminateServerPipeline so the termination
 * does not wait for every backup, or by backups:prune once the days of
 * *Keep backups of terminated servers* are over (§6). Tried again later when the storage does
 * not answer; a backup that still cannot be deleted keeps its row (under
 * the terminated server) and is logged, so it can be found and removed by
 * hand.
 */
class DeleteBackupVolume implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Longer than DeleteBackupPipeline's wait for the delete task. */
    public int $timeout = 900;

    public int $uniqueFor = 1800;

    private const int RETRY_SECONDS = 300;

    public function __construct(public int $backupId) {}

    public function uniqueId(): string
    {
        return (string) $this->backupId;
    }

    public function handle(DeleteBackupPipeline $pipeline): void
    {
        $backup = Backup::query()->with(['cluster', 'node', 'server'])->find($this->backupId);

        if ($backup === null || $backup->isPinned() || ! self::isDue($backup->server)) {
            return;
        }

        // Skip while an API/admin DeleteBackup task is already removing this server's backup.
        $activeDelete = Task::query()
            ->where('server_id', $backup->server_id)
            ->where('type', TaskType::DeleteBackup)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->exists();

        if ($activeDelete) {
            return;
        }

        try {
            $pipeline->remove($backup);
        } catch (Throwable $e) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::RETRY_SECONDS);

                return;
            }

            Log::warning('A backup of a terminated server could not be deleted from its storage.', [
                'backup' => $backup->uuid,
                'storage' => $backup->storage,
                'volume' => $backup->volume,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** The job may have waited across a restore of the panel's database, where the server lives again. */
    private static function isDue(?Server $server): bool
    {
        return $server?->status === ServerStatus::Terminating || ($server?->status === ServerStatus::Terminated
            && $server->terminated_at?->isAfter(now()->subDays((int) PanelSettings::get('backups_keep_terminated_days'))) !== true);
    }
}
