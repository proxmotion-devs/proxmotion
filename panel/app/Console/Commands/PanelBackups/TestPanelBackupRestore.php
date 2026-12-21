<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:test {backup : The uuid}')]
#[Description('Restore a panel backup into a temporary database and compare its rows; the live database is not touched (docs/adr/0068 §6)')]
class TestPanelBackupRestore extends Command
{
    use DescribesErrors;

    public function handle(PanelBackups $backups): int
    {
        $backup = PanelBackup::query()->where('uuid', $this->text($this->argument('backup')))->first();

        if ($backup === null) {
            $this->components->error((new PanelBackupFailed('No backup has this uuid.'))->getMessage());

            return self::FAILURE;
        }

        if (! $backups->testRestore($backup)) {
            $this->components->error($this->describe($backup->restore_test_error));

            return self::FAILURE;
        }

        $this->components->info('The backup restored into a test database with every row.');

        return self::SUCCESS;
    }
}
