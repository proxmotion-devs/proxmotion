<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackupStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:fetch {target : s3, sftp, smb or google} {name : The archive file name}')]
#[Description('Copy a panel backup from a remote target into the local backup directory, e.g. to restore it on a new host (docs/adr/0070)')]
class FetchPanelBackup extends Command
{
    use DescribesErrors;

    public function handle(PanelBackupStore $store): int
    {
        $target = $this->text($this->argument('target'));

        if (! in_array($target, PanelBackupStore::TARGETS, true)) {
            $this->components->error('The target must be s3, sftp, smb or google.');

            return self::INVALID;
        }

        try {
            $path = $store->fetch($target, $this->text($this->argument('name')));
        } catch (PanelBackupFailed $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Saved as '.basename($path).'. Restore it with php artisan panel-backups:restore '.basename($path));

        return self::SUCCESS;
    }
}
