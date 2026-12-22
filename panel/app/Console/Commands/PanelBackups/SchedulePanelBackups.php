<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\PanelBackups;
use App\Jobs\PanelBackups\VerifyPanelBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:schedule')]
#[Description('Take the scheduled panel backup when one is due (docs/adr/0068 §4)')]
class SchedulePanelBackups extends Command
{
    public function handle(PanelBackups $backups): int
    {
        if ($backups->due() === null) {
            return self::SUCCESS;
        }

        $backup = $backups->create('scheduled');
        VerifyPanelBackup::after($backup);
        $this->components->info("Scheduled panel backup {$backup->uuid}: {$backup->status}.");

        return $backup->status === 'succeeded' ? self::SUCCESS : self::FAILURE;
    }
}
