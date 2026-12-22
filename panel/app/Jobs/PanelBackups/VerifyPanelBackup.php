<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Decrypts a panel backup and checks every entry; the result is recorded on
 * its row (docs/adr/0068 §2).
 */
class VerifyPanelBackup implements ShouldQueue
{
    use Queueable, ShowsPendingWork;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $backupId) {}

    public function handle(PanelBackups $backups): void
    {
        $backup = PanelBackup::query()->find($this->backupId);

        if ($backup !== null) {
            $backups->verify($backup);
        }
    }
}
