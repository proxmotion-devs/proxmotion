<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A backup an administrator started from the Panel backups page
 * (docs/adr/0068 §6). The attempt and its failure are recorded on its row.
 */
class RunPanelBackup implements ShouldQueue
{
    use Queueable, ShowsPendingWork;

    public int $tries = 1;

    /** Shorter than the queue's retry_after (1860 s). */
    public int $timeout = 1800;

    public function __construct(public ?int $userId = null) {}

    public function handle(PanelBackups $backups): void
    {
        try {
            VerifyPanelBackup::after($backups->create('manual', User::query()->find($this->userId)));
        } catch (PanelBackupFailed) {
            // Another backup or restore holds the lock: nothing was started.
        }
    }
}
