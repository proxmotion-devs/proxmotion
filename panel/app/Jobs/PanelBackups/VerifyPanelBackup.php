<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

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

    /**
     * Every backup is checked once it was taken: one nobody checked is no
     * safety net, and the checks before an upgrade ask for it.
     */
    public static function after(PanelBackup $backup): void
    {
        if ($backup->status !== 'succeeded') {
            return;
        }

        try {
            (new self($backup->id))->start();
        } catch (Throwable $error) {
            // The backup itself is fine; it can still be checked by hand.
            report($error);
        }
    }

    public function handle(PanelBackups $backups): void
    {
        $backup = PanelBackup::query()->find($this->backupId);

        if ($backup !== null) {
            $backups->verify($backup);
        }
    }
}
