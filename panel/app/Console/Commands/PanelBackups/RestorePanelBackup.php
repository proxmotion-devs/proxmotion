<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\PanelBackupFailed;
use App\Domain\PanelBackups\PanelBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:restore
    {backup : The uuid, the file name in the backup directory, or a path}
    {--force : Do not ask for confirmation}
    {--allow-different-app-key : Restore although the backup was taken with another APP_KEY (encrypted values stay unreadable)}
    {--no-safety-backup : Do not back up the current state first}')]
#[Description('Replace the panel database, branding and theme packages with a backup; works while the panel is down (docs/adr/0068 §7)')]
class RestorePanelBackup extends Command
{
    use DescribesErrors;

    public function handle(PanelBackups $backups): int
    {
        try {
            $path = $backups->resolve($this->text($this->argument('backup')));
            $this->components->task('Checking the archive');
            $preview = $backups->inspect($path);
        } catch (PanelBackupFailed $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Taken by version', $preview['panel_version']);
        $this->components->twoColumnDetail('Taken at', $preview['created_at']);
        $this->components->twoColumnDetail('Tables / rows', count($preview['tables']).' / '.$preview['rows']);
        $this->components->twoColumnDetail('Files', (string) $preview['files']);
        $this->components->twoColumnDetail('Same APP_KEY', $preview['app_key_matches'] ? 'yes' : 'NO');
        $this->components->twoColumnDetail('Fits this version', $preview['compatible'] ? 'yes' : 'NO');

        if (! $this->option('force') && ! $this->confirm('This replaces every record of the panel with the backup. Changes since it was taken are lost. Continue?')) {
            $this->components->info('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $backups->restore(
                $path,
                allowDifferentAppKey: (bool) $this->option('allow-different-app-key'),
                safetyBackup: ! $this->option('no-safety-backup'),
                progress: fn (string $step) => $this->components->info($step),
            );
        } catch (PanelBackupFailed $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->info('The panel was restored from '.basename($path).'.');

        return self::SUCCESS;
    }
}
