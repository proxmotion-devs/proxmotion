<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Restores a panel backup into a temporary database and compares its rows;
 * the live database is never touched (docs/adr/0068 §6).
 */
class TestPanelBackupRestore implements ShouldQueue
{
    use Queueable, ShowsPendingWork;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $backupId) {}

    public function handle(PanelBackups $backups): void
    {
        $backup = PanelBackup::query()->find($this->backupId);

        if ($backup !== null) {
            $backups->testRestore($backup);
        }
    }
}
