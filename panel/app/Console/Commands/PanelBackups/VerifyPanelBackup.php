<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:verify {backup : The uuid, the file name or a path}')]
#[Description('Decrypt a panel backup and check every entry against its manifest (docs/adr/0068 §2)')]
class VerifyPanelBackup extends Command
{
    use DescribesErrors;

    public function handle(PanelBackups $backups): int
    {
        $reference = $this->text($this->argument('backup'));
        $backup = PanelBackup::query()->where('uuid', $reference)->orWhere('file', $reference)->first();

        try {
            if ($backup !== null) {
                if (! $backups->verify($backup)) {
                    $this->components->error($this->describe($backup->verify_error));

                    return self::FAILURE;
                }
            } else {
                $backups->inspect($backups->resolve($reference));
            }
        } catch (PanelBackupFailed $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The archive is intact.');

        return self::SUCCESS;
    }
}
