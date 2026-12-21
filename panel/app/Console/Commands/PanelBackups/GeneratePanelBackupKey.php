<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Domain\PanelBackups\BackupKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-backups:key')]
#[Description('Write a new backup key into an empty PROXMOTION_BACKUP_KEY= line of .env; never prints or replaces a key (docs/adr/0068 §2)')]
class GeneratePanelBackupKey extends Command
{
    private const string EMPTY_LINE = '/^PROXMOTION_BACKUP_KEY=[ \t]*$/m';

    public static function hasEmptyLine(string $file): bool
    {
        return is_file($file) && preg_match(self::EMPTY_LINE, (string) file_get_contents($file)) === 1;
    }

    public function handle(): int
    {
        if (filled(config('proxmotion.panel_backups.key'))) {
            $this->components->info('A backup key is set already: it was not changed.');

            return self::SUCCESS;
        }

        $file = $this->laravel->environmentFilePath();

        if (! self::hasEmptyLine($file)) {
            $this->components->error('Add an empty PROXMOTION_BACKUP_KEY= line to .env first, or set the variable yourself (see the panel backups guide).');

            return self::FAILURE;
        }

        $key = BackupKeys::generate();
        file_put_contents($file, (string) preg_replace(self::EMPTY_LINE, 'PROXMOTION_BACKUP_KEY='.$key, (string) file_get_contents($file), 1));
        config(['proxmotion.panel_backups.key' => $key]);

        $this->components->info('A backup key was written to .env. Keep a copy of it with APP_KEY outside this server: without it no backup can be opened.');

        return self::SUCCESS;
    }
}
