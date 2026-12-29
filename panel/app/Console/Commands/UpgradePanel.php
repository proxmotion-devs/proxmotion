<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PreparesPanel;
use App\Domain\Errors\OperationErrors;
use App\Domain\Extensions\Extensions;
use App\Domain\Installation\PanelUpdates;
use App\Domain\Installation\Requirements;
use App\Domain\Installation\UpgradeHistory;
use App\Domain\PanelBackups\BackupKeys;
use App\Domain\PanelBackups\PanelBackups;
use App\Models\PanelBackup;
use App\Models\PanelUpgrade;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;
use Throwable;

#[Signature('proxmotion:upgrade
    {--when-needed : Only when migrations are pending: otherwise check the requirements and change nothing (the migrate role of the Docker images, docs/adr/0054)}
    {--keep-down : Keep maintenance mode active for the native updater to verify the release}
    {--skip-backup : Do not take a pre-update panel backup before migrating (docs/adr/0068 §8)}')]
#[Description('Upgrade the panel after its code changed: maintenance mode, migrate, cache, restart workers (docs/adr/0052)')]
class UpgradePanel extends Command
{
    use PreparesPanel;

    /** Restarts that exist only when their package is installed. */
    private const array OPTIONAL_RESTARTS = ['reverb:restart'];

    /** What the marker of a failed upgrade holds instead of its start time. */
    private const string STOPPED = 'stopped';

    private const string STAYS_DOWN = 'The panel stays in maintenance mode. Fix the cause and run proxmotion:upgrade again, or open it as it is with php artisan up.';

    public function handle(Requirements $requirements): int
    {
        $options = array_values(array_filter(
            ['--when-needed', '--keep-down', '--skip-backup'],
            fn (string $flag): bool => (bool) $this->option(substr($flag, 2)),
        ));

        return $this->prepare($options, fn () => $this->upgrade($requirements));
    }

    private function upgrade(Requirements $requirements): int
    {
        if (! $this->checkRequirements($requirements)) {
            return self::FAILURE;
        }

        // New code in containers comes with new containers: without migrations there is
        // nothing to close the panel for, e.g. after only .env changed (docs/adr/0054).
        if ($this->option('when-needed')) {
            $pending = false;

            if (! $this->attempt(function () use (&$pending): bool {
                $pending = $this->hasPendingMigrations();

                return true;
            })) {
                return self::FAILURE;
            }

            // A failed earlier upgrade closed the panel: finish it, so it opens again.
            $leftDown = $this->laravel->isDownForMaintenance() && is_file(self::upgradeMarker($this->laravel->storagePath()));

            if (! $pending && ! $leftDown) {
                $this->laravel->make(PanelUpdates::class)->recordInstalledVersion();
                $this->components->info('No migrations are pending: the panel stays open.');
                $this->nameUnfitExtensions();

                return self::SUCCESS;
            }
        }

        // An administrator's own maintenance mode stays after the upgrade. One an earlier,
        // failed upgrade left (the marker says so) is the upgrade's: it ends with this one.
        $marker = self::upgradeMarker($this->laravel->storagePath());
        $wasDown = $this->laravel->isDownForMaintenance() && ! is_file($marker);

        if (! $this->laravel->isDownForMaintenance()) {
            if ($this->call('down', ['--retry' => 60]) !== self::SUCCESS) {
                $this->components->error('The panel could not go into maintenance mode: nothing was changed.');

                return self::FAILURE;
            }

            @file_put_contents($marker, (string) time());
        } elseif (is_file($marker)) {
            // Running again: no longer the one that stopped.
            self::rewriteMarker($marker, (string) time());
        }

        $pending = 0;
        $this->attempt(function () use (&$pending): bool {
            $pending = $this->pendingMigrations();

            return true;
        });

        $backup = $pending > 0 ? $this->backUp() : null;

        if ($backup === false) {
            return $this->staysDown();
        }

        $history = new UpgradeHistory;
        $history->start($pending, $backup);

        // A half-migrated database or stale caches are worse than a closed panel.
        if (! $this->migrate() || ! $this->attempt(fn () => $this->cacheForProduction() && $this->restartWorkers())) {
            $history->finish(false, 'The upgrade failed while migrating or caching.');
            app(OperationErrors::class)->panelUpgradeFailed((string) config('proxmotion.version'), 'The upgrade failed while migrating or caching.');

            return $this->staysDown();
        }

        $history->finish(true);
        $this->laravel->make(PanelUpdates::class)->recordInstalledVersion();
        app(OperationErrors::class)->panelUpgraded();

        if (! $wasDown && ! $this->option('keep-down')) {
            if ($this->call('up') !== self::SUCCESS) {
                $this->components->error('The panel is upgraded but could not leave maintenance mode: run php artisan up.');

                return self::FAILURE;
            }

            @unlink($marker);
        }

        $this->components->info('Proxmotion is upgraded to '.config('proxmotion.version').'.');
        $this->nameUnfitExtensions();

        return self::SUCCESS;
    }

    /** They stop reading and the panel runs without them (docs/adr/0109 §12): never a reason to fail. */
    private function nameUnfitExtensions(): void
    {
        try {
            $unfit = $this->laravel->make(Extensions::class)->unfitFor((string) config('proxmotion.version'))['unfit'];
        } catch (Throwable $error) {
            report($error);

            return;
        }
        if ($unfit !== []) {
            $this->components->warn('Extensions that were not made for this version read nothing until one that fits is installed: '.implode(', ', array_keys($unfit)).'.');
        }
    }

    private function staysDown(): int
    {
        $marker = self::upgradeMarker($this->laravel->storagePath());

        if (is_file($marker)) {
            self::rewriteMarker($marker, self::STOPPED);
        }

        $this->components->error(self::STAYS_DOWN);

        return self::FAILURE;
    }

    /**
     * The file's time stays the one the panel was closed at: backupOfInterruptedUpgrade()
     * tells by it whether the panel was open since the backup.
     */
    private static function rewriteMarker(string $marker, string $text): void
    {
        clearstatcache(true, $marker);
        $closedAt = @filemtime($marker);
        @file_put_contents($marker, $text);

        if ($closedAt !== false) {
            @touch($marker, $closedAt);
        }
    }

    /**
     * Whether the panel is closed because an upgrade failed, not while one runs: the
     * maintenance page says so, since nobody can open *Updates* then.
     */
    public static function stopped(): bool
    {
        return @file_get_contents(self::upgradeMarker(storage_path())) === self::STOPPED;
    }

    /**
     * The file that says the maintenance mode is the upgrade's own, not an
     * administrator's (also written by deploy/installer/install.sh).
     */
    public static function upgradeMarker(string $storagePath): string
    {
        return $storagePath.'/framework/proxmotion-upgrade.down';
    }

    /**
     * A pre-update panel backup (docs/adr/0068 §8): its uuid, null when none
     * was taken (no backup key, or --skip-backup), false when it failed.
     */
    private function backUp(): string|false|null
    {
        if ($this->option('skip-backup')) {
            $this->components->warn('No pre-update panel backup was taken (--skip-backup).');

            return null;
        }

        if (! BackupKeys::configured()) {
            $this->components->warn('No pre-update panel backup was taken: PROXMOTION_BACKUP_KEY is not set (see the panel backups guide).');

            return null;
        }

        if (($taken = $this->backupOfInterruptedUpgrade()) !== null) {
            $this->components->info("Pre-update panel backup {$taken->file} of the interrupted upgrade kept.");

            return $taken->uuid;
        }

        try {
            $backup = $this->laravel->make(PanelBackups::class)->create('pre_update', throw: true);
        } catch (Throwable $error) {
            $this->components->error('The pre-update panel backup failed: '.$error->getMessage().' Fix it, or run the upgrade again with --skip-backup.');

            return false;
        }

        $this->components->info("Pre-update panel backup {$backup->file} taken.");

        return $backup->uuid;
    }

    /**
     * The backup the last, unfinished attempt took, while the panel stayed
     * closed since: nothing changed after it but the migrations that attempt
     * ran, and a backup of a half-migrated database fits no version.
     */
    private function backupOfInterruptedUpgrade(): ?PanelBackup
    {
        if (! Schema::hasTable('panel_upgrades')) {
            return null;
        }

        $attempt = PanelUpgrade::query()->latest('id')->first();

        if ($attempt === null || $attempt->status === 'succeeded' || $attempt->backup_uuid === null) {
            return null;
        }

        $backup = PanelBackup::query()->succeeded()->where('uuid', $attempt->backup_uuid)->first();
        $path = $backup?->path();
        $marker = self::upgradeMarker($this->laravel->storagePath());

        // Opening the panel removes the marker, so one older than the backup means it was never open since.
        // Both times are the file system's.
        return $path !== null && is_file($path) && is_file($marker) && filemtime($marker) <= filemtime($path) ? $backup : null;
    }

    private function pendingMigrations(): int
    {
        /** @var Migrator $migrator */
        $migrator = $this->laravel->make('migrator');
        $files = array_keys($migrator->getMigrationFiles([...$migrator->paths(), $this->laravel->databasePath('migrations')]));

        if (! $migrator->repositoryExists()) {
            return count($files);
        }

        return count(array_diff($files, $migrator->getRepository()->getRan()));
    }

    private function hasPendingMigrations(): bool
    {
        /** @var Migrator $migrator */
        $migrator = $this->laravel->make('migrator');

        if (! $migrator->repositoryExists()) {
            return true;
        }

        $files = $migrator->getMigrationFiles([...$migrator->paths(), $this->laravel->databasePath('migrations')]);

        return array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== [];
    }

    /**
     * Before the panel opens: workers paused by the maintenance mode see the
     * signal, quit and are started on the new code by their supervisor.
     */
    private function restartWorkers(): bool
    {
        $commands = ['queue:restart', ...array_filter(
            self::OPTIONAL_RESTARTS,
            fn (string $command) => (bool) $this->getApplication()?->has($command),
        )];

        foreach ($commands as $command) {
            if ($this->callSilently($command) !== self::SUCCESS) {
                $this->components->error("{$command} failed.");

                return false;
            }
        }

        $this->components->info('Queue workers and Reverb told to restart.');

        return true;
    }
}
