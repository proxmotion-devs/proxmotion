<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\BackupEmail;
use App\Domain\PanelBackups\PanelBackups;
use App\Jobs\PanelBackups\VerifyPanelBackup;
use App\Models\PanelBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:create {--kind=manual : manual, scheduled or pre_update}')]
#[Description('Back up the panel now: database, branding and theme packages, encrypted (docs/adr/0068)')]
class CreatePanelBackup extends Command
{
    use DescribesErrors;

    public function handle(PanelBackups $backups): int
    {
        $kind = $this->text($this->option('kind'));

        if (! in_array($kind, ['manual', 'scheduled', 'pre_update'], true)) {
            $this->components->error('The kind must be manual, scheduled or pre_update.');

            return self::INVALID;
        }

        $backup = $backups->create($kind);

        if ($backup->status !== 'succeeded') {
            $this->components->error($this->describe($backup->error));

            return self::FAILURE;
        }

        $this->components->info("Backup {$backup->uuid} saved as {$backup->file}.");
        $this->reportCopies($backup);

        if ($kind !== 'pre_update' && BackupEmail::recipient() !== null) {
            VerifyPanelBackup::after($backup);
        }

        return self::SUCCESS;
    }

    private function reportCopies(PanelBackup $backup): void
    {
        foreach ($backup->copies ?? [] as $target => $copy) {
            if ($copy['status'] === 'succeeded') {
                $this->components->info("Copied to {$target}.");
            } else {
                $this->components->warn("The copy to {$target} failed: ".$this->describe($copy['error'] ?? null));
            }
        }
    }
}
