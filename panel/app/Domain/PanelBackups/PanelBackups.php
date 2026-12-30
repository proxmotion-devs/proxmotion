<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use App\Console\Commands\UpgradePanel;
use App\Domain\Errors\OperationErrors;
use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Models\AuditLog;
use App\Models\PanelBackup;
use App\Models\User;
use App\Support\Time\PanelTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes, checks, prunes and restores backups of the panel itself
 * (docs/adr/0068). One backup or restore runs at a time on all servers.
 */
final class PanelBackups
{
    public const array SCHEDULES = ['none', 'daily', 'weekly', 'monthly'];

    /** Pre-update and pre-restore backups kept of each kind. */
    public const int KEEP_SAFETY = 3;

    private const string LOCK = 'panel-backups';

    private const string TEST_CONNECTION = 'panel_backup_test';

    public function __construct(
        private readonly PanelArchive $archive,
        private readonly PanelBackupStore $store,
    ) {}

    /**
     * Take a backup now. A failure is recorded on the returned row (and
     * rethrown with $throw), so the history shows every attempt.
     */
    public function create(string $kind = 'manual', ?User $user = null, bool $throw = false): PanelBackup
    {
        $lock = $this->lock();

        try {
            return $this->createLocked($kind, $user, $throw);
        } finally {
            $lock->release();
        }
    }

    private function createLocked(string $kind, ?User $user, bool $throw): PanelBackup
    {
        $backup = new PanelBackup;
        $backup->forceFill([
            'kind' => $kind,
            'status' => 'running',
            'panel_version' => (string) config('proxmotion.version'),
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'started_at' => now(),
        ])->save();

        try {
            BackupKeys::cipher();
            PanelBackupStore::prepare();
            $name = 'proxmotion-'.now()->utc()->format('Ymd\THis\Z').'-'.$backup->uuid.'.pmxbackup';
            $partial = PanelBackupStore::directory().'/'.$name.'.partial';
            $built = $this->archive->build($partial, $kind, new DatabaseDump);
            rename($partial, PanelBackupStore::directory().'/'.$name);

            $tables = $built['manifest']['tables'];
            $backup->forceFill([
                'status' => 'succeeded',
                'file' => $name,
                'size_bytes' => $built['size'],
                'sha256' => $built['sha256'],
                'summary' => [
                    'tables' => $tables,
                    'rows' => array_sum($tables),
                    'files' => count(array_filter(array_keys($built['manifest']['entries']), fn (int|string $entry): bool => str_starts_with((string) $entry, 'files/'))),
                    'migrations' => count($built['manifest']['migrations']),
                    'driver' => $built['manifest']['driver'],
                    'schema_version' => $built['manifest']['schema_version'],
                ],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $error) {
            if (isset($partial)) {
                @unlink($partial);
            }

            $this->fail($backup, $error);

            if ($throw) {
                throw $error instanceof PanelBackupFailed ? $error : new PanelBackupFailed('The backup failed: :error', ['error' => Str::limit($error->getMessage(), 300)]);
            }

            return $backup;
        }

        app(OperationErrors::class)->panelBackupSucceeded('create');
        app(AdminNotifier::class)->recovered(NotificationEvent::PanelBackupFailed);
        $this->copy($backup);
        $this->prune();

        return $backup;
    }

    /**
     * Send the archive to every chosen remote target. A failed copy never
     * fails the backup: the local copy stays and the failure is recorded.
     */
    public function copy(PanelBackup $backup): void
    {
        $copies = $backup->copies ?? [];

        foreach ($this->store->chosen() as $target) {
            try {
                $this->store->upload($target, (string) $backup->file);
                $copies[$target] = ['status' => 'succeeded', 'at' => now()->toIso8601String()];
                app(OperationErrors::class)->panelBackupCopied($target);
            } catch (Throwable $error) {
                app(OperationErrors::class)->panelBackupCopyFailed($backup, $target, $error);
                report($error);
                $copies[$target] = ['status' => 'failed', 'at' => now()->toIso8601String(), 'error' => $this->error($error)];
            }
        }

        $backup->forceFill(['copies' => $copies === [] ? null : $copies])->save();
    }

    /**
     * Decrypt the archive and check every entry; records the result.
     */
    public function verify(PanelBackup $backup): bool
    {
        $firstCheck = $backup->verified_at === null;

        try {
            $this->archive->open($this->localPath($backup), fn (array $manifest): bool => true);
            $backup->forceFill(['verified_at' => now(), 'verify_ok' => true, 'verify_error' => null])->save();
            app(OperationErrors::class)->panelBackupSucceeded('verify');
        } catch (Throwable $error) {
            $backup->forceFill(['verified_at' => now(), 'verify_ok' => false, 'verify_error' => $this->error($error)])->save();
            app(OperationErrors::class)->panelBackupFailed($backup, 'verify', $error);

            return false;
        }

        // Rechecking an older backup must not silently send it to a new mailbox.
        if (! $firstCheck) {
            return true;
        }

        try {
            app(BackupEmail::class)->queue($backup);
        } catch (Throwable $error) {
            // Even an unavailable queue or settings cache cannot undo verification.
            app(OperationErrors::class)->panelBackupEmailFailed($backup->uuid, BackupEmail::FAILED, $error);
        }

        return true;
    }

    /**
     * What a restore of $path would bring back, after checking the archive.
     *
     * @return array{panel_version: string, schema_version: string, created_at: string, kind: string, driver: string, tables: array<string, int>, rows: int, files: int, migrations: int, compatible: bool, missing_migrations: list<string>, extra_migrations: list<string>, app_key_matches: bool}
     */
    public function inspect(string $path): array
    {
        return $this->archive->open($path, fn (array $manifest): array => $this->describe($manifest));
    }

    /**
     * Restore the archive into a temporary SQLite database that the same
     * migrations created, and compare the row counts; the live database is
     * never touched (docs/adr/0068 §6).
     */
    public function testRestore(PanelBackup $backup): bool
    {
        $database = PanelBackupStore::directory().'/.restore-test-'.Str::random(12).'.sqlite';

        try {
            if (! extension_loaded('pdo_sqlite')) {
                throw new PanelBackupFailed('Test restores need the PHP extension pdo_sqlite. On a native install, run apt-get install php8.4-sqlite3 and restart proxmotion-worker.');
            }

            $this->archive->open($this->localPath($backup), function (array $manifest, string $content) use ($database): void {
                $this->assertCompatible($this->describe($manifest));
                touch($database);
                $connection = config('database.connections.sqlite');
                config(['database.connections.'.self::TEST_CONNECTION => [...(is_array($connection) ? $connection : []), 'driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => false, 'prefix' => '']]);
                DB::purge(self::TEST_CONNECTION);

                if (Artisan::call('migrate', ['--database' => self::TEST_CONNECTION, '--force' => true]) !== 0) {
                    throw new PanelBackupFailed('The migrations could not create a test database.');
                }

                /** @var array<string, int> $tables */
                $tables = $manifest['tables'];
                $dump = new DatabaseDump(self::TEST_CONNECTION);
                $tables = array_diff_key($tables, array_flip($dump->unknown(array_keys($tables))));
                $counts = $dump->import($content.'/database', array_keys($tables));

                foreach ($tables as $table => $rows) {
                    $found = DB::connection(self::TEST_CONNECTION)->table($table)->count();

                    if (($counts[$table] ?? null) !== $rows || $found !== $rows) {
                        throw new PanelBackupFailed('The table :table restored :found of :rows rows.', ['table' => $table, 'found' => $found, 'rows' => $rows]);
                    }
                }
            });

            $backup->forceFill(['restore_tested_at' => now(), 'restore_test_ok' => true, 'restore_test_error' => null])->save();

            return true;
        } catch (Throwable $error) {
            $backup->forceFill(['restore_tested_at' => now(), 'restore_test_ok' => false, 'restore_test_error' => $this->error($error)])->save();

            return false;
        } finally {
            DB::purge(self::TEST_CONNECTION);
            config(['database.connections.'.self::TEST_CONNECTION => null]);
            File::delete([$database, $database.'-wal', $database.'-shm', $database.'-journal']);
        }
    }

    /**
     * Replace the panel's database and files with the archive's
     * (docs/adr/0068 §7). Throws PanelBackupFailed before changing anything
     * when the archive or its version does not fit. A failure after the
     * database was wiped leaves the panel in maintenance mode.
     *
     * @param  callable(string): void|null  $progress  told each step, for the CLI
     */
    public function restore(string $path, ?User $user = null, bool $allowDifferentAppKey = false, bool $safetyBackup = true, ?callable $progress = null): void
    {
        $progress ??= static function (string $step): void {};
        $lock = $this->lock();

        try {
            $this->archive->open($path, function (array $manifest, string $content) use ($user, $allowDifferentAppKey, $safetyBackup, $progress, $path): void {
                $description = $this->describe($manifest);
                $this->assertCompatible($description);

                if (! $description['app_key_matches'] && ! $allowDifferentAppKey) {
                    throw new PanelBackupFailed('This backup was taken with another APP_KEY: encrypted values in it could not be read. Restore it with the APP_KEY it was taken with.');
                }

                // A restore that stopped after it dropped the tables: nothing is left to
                // record in or to back up, and the kept rows are in its file.
                $kept = $this->interruptedKeptRows();

                if ($kept === null) {
                    AuditLog::record('panel.backup_restore_started', $user, null, [
                        'file' => basename($path), 'panel_version' => $description['panel_version'], 'created_at' => $description['created_at'],
                    ]);
                }

                $safety = null;

                if ($kept === null && $safetyBackup && BackupKeys::configured()) {
                    $progress('Taking a backup of the current state first');
                    $safety = $this->createLocked('pre_restore', $user, true);
                }

                $progress('Entering maintenance mode');
                $wasDown = app()->isDownForMaintenance();

                if (! $wasDown) {
                    Artisan::call('down', ['--retry' => 60]);
                    @file_put_contents(UpgradePanel::upgradeMarker(storage_path()), (string) time());
                }

                $kept ??= $this->keptRows();
                $unknown = [];

                try {
                    $progress('Replacing the database');

                    /** @var array<string, int> $tables */
                    $tables = $manifest['tables'];
                    $dump = new DatabaseDump;

                    // Same schema: only the rows change. Another one (a rollback to an older
                    // release), or one that lost a table: rebuilt by this code's migrations first.
                    if ($this->sortedRan() !== $this->sorted($manifest['migrations']) || $dump->unknown(array_keys($tables)) !== []) {
                        // They live only in memory otherwise, until putBack().
                        PanelBackupStore::prepare();
                        File::replace($this->keptRowsPath(), json_encode($kept, JSON_THROW_ON_ERROR), 0600);
                        // Not db:wipe, which AppServiceProvider prohibits in production.
                        DB::getSchemaBuilder()->dropAllTables();

                        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
                            throw new PanelBackupFailed('The migrations failed after the database was emptied.');
                        }
                    }

                    $unknown = $dump->unknown(array_keys($tables));

                    if ($unknown !== []) {
                        $progress('Leaving out tables this version does not have: '.implode(', ', $unknown));
                    }

                    $dump->import($content.'/database', array_values(array_diff(array_keys($tables), $unknown)));
                    $this->putBack($kept);
                    File::delete($this->keptRowsPath());

                    $progress('Replacing branding and theme files');
                    $this->restoreFiles($content.'/files');

                    $progress('Ending what was under way when the backup was taken');
                    app(InterruptedWork::class)->end();
                } catch (Throwable $error) {
                    throw new PanelBackupFailed($safety === null
                        ? 'The restore failed after the database was emptied: the panel stays in maintenance mode. :error'
                        : 'The restore failed after the database was emptied: the panel stays in maintenance mode. Restore the backup :backup taken just before. :error', [
                            'error' => Str::limit($error->getMessage(), 300),
                            'backup' => (string) $safety?->file,
                        ]);
                }

                PanelSettings::flush();
                Artisan::call('queue:restart');

                $restoredBy = $user !== null && User::query()->whereKey($user->id)->exists() ? $user : null;
                AuditLog::record('panel.backup_restored', $restoredBy, null, [
                    'file' => basename($path), 'panel_version' => $description['panel_version'], 'created_at' => $description['created_at'],
                    'rows' => $description['rows'], 'by' => $user?->name, 'safety_backup' => $safety?->uuid,
                    ...($unknown === [] ? [] : ['tables_left_out' => implode(', ', $unknown)]),
                ]);

                $restored = PanelBackup::query()->where('file', basename($path))->first();
                $restored?->forceFill(['restored_at' => now()])->save();

                if (! $wasDown) {
                    $progress('Leaving maintenance mode');
                    Artisan::call('up');
                    @unlink(UpgradePanel::upgradeMarker(storage_path()));
                }
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the oldest scheduled backups beyond the kept number, and the
     * oldest pre-update and pre-restore backups beyond KEEP_SAFETY.
     */
    public function prune(): void
    {
        $keep = max(1, (int) PanelSettings::get('panel_backup_keep'));

        foreach (['scheduled' => $keep, 'pre_update' => self::KEEP_SAFETY, 'pre_restore' => self::KEEP_SAFETY] as $kind => $count) {
            PanelBackup::query()->succeeded()->where('kind', $kind)->latest('id')->skip($count)->take(1000)->get()
                ->each(fn (PanelBackup $backup) => $this->delete($backup));
        }

        PanelBackup::query()->where('status', 'failed')->where('created_at', '<', now()->subDays(90))->delete();
    }

    /**
     * Remove the archive locally and on every target it was copied to, then
     * its row.
     */
    public function delete(PanelBackup $backup): void
    {
        foreach (array_keys($backup->copies ?? []) as $target) {
            try {
                if ($this->store->isConfigured($target) && $backup->file !== null) {
                    $this->store->delete($target, $backup->file);
                }
            } catch (Throwable $error) {
                report($error);
            }
        }

        if (($path = $backup->path()) !== null) {
            File::delete($path);
        }

        $backup->delete();
    }

    /**
     * The scheduled moment a backup is due for now, or null when none is
     * (no schedule, before its time, or one was taken for it already).
     */
    public function due(?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $moment = $this->scheduledMoment($now);

        if ($moment === null || $now->lt($moment)) {
            return null;
        }

        $taken = PanelBackup::query()->where('kind', 'scheduled')->where('created_at', '>=', $moment->utc())->exists();

        return $taken ? null : $moment;
    }

    /**
     * When the next scheduled backup starts: the moment due now, else the
     * next one of the schedule; null without a schedule.
     */
    public function next(?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $moment = $this->scheduledMoment($now);

        if ($moment === null || $now->lt($moment) || $this->due($now) !== null) {
            return $moment;
        }

        return match (PanelSettings::get('panel_backup_schedule')) {
            'weekly' => $moment->addWeek(),
            'monthly' => $moment->addMonthNoOverflow(),
            default => $moment->addDay(),
        };
    }

    /**
     * The schedule's moment in the current day, week or month.
     */
    private function scheduledMoment(CarbonImmutable $now): ?CarbonImmutable
    {
        $now = PanelTime::local($now);
        $schedule = PanelSettings::get('panel_backup_schedule');
        $time = (string) PanelSettings::get('panel_backup_time');

        if (! in_array($schedule, ['daily', 'weekly', 'monthly'], true) || ! preg_match('/\A([01]\d|2[0-3]):([0-5]\d)\z/', $time, $hm)) {
            return null;
        }

        $day = match ($schedule) {
            'daily' => $now->startOfDay(),
            'weekly' => $now->startOfWeek(CarbonImmutable::MONDAY),
            'monthly' => $now->startOfMonth(),
        };

        return $day->setTime((int) $hm[1], (int) $hm[2]);
    }

    /**
     * The local archive of $backup, fetched from its first good remote copy
     * when the local file is gone.
     */
    public function localPath(PanelBackup $backup): string
    {
        if ($backup->file === null) {
            throw new PanelBackupFailed('This backup has no archive.');
        }

        if ($backup->hasFile()) {
            return (string) $backup->path();
        }

        foreach ($backup->copies ?? [] as $target => $copy) {
            if ($copy['status'] === 'succeeded' && $this->store->isConfigured($target)) {
                return $this->store->fetch($target, $backup->file);
            }
        }

        throw new PanelBackupFailed('The archive file :file does not exist.', ['file' => $backup->file]);
    }

    /**
     * Find an archive by a backup's uuid, its file name or a path.
     */
    public function resolve(string $reference): string
    {
        $backup = Str::isUuid($reference) ? PanelBackup::query()->where('uuid', $reference)->first() : null;

        if ($backup !== null) {
            return $this->localPath($backup);
        }

        if (PanelBackupStore::validName($reference) && is_file(PanelBackupStore::path($reference))) {
            return PanelBackupStore::path($reference);
        }

        if (is_file($reference)) {
            return $reference;
        }

        throw new PanelBackupFailed('The archive file :file does not exist.', ['file' => basename($reference)]);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array{panel_version: string, schema_version: string, created_at: string, kind: string, driver: string, tables: array<string, int>, rows: int, files: int, migrations: int, compatible: bool, missing_migrations: list<string>, extra_migrations: list<string>, app_key_matches: bool}
     */
    private function describe(array $manifest): array
    {
        /** @var list<string> $ran */
        $ran = array_values(array_filter($manifest['migrations'], is_string(...)));
        $code = DatabaseDump::codeMigrations();
        /** @var array<string, int> $tables */
        $tables = array_map(intval(...), $manifest['tables']);
        $missing = array_values(array_diff($ran, $code));
        $extra = array_values(array_diff($code, $ran));

        return [
            'panel_version' => (string) ($manifest['panel_version'] ?? ''),
            'schema_version' => (string) ($manifest['schema_version'] ?? $manifest['panel_version'] ?? ''),
            'created_at' => (string) ($manifest['created_at'] ?? ''),
            'kind' => (string) ($manifest['kind'] ?? ''),
            'driver' => (string) ($manifest['driver'] ?? ''),
            'tables' => $tables,
            'rows' => array_sum($tables),
            'files' => count(array_filter(array_keys($manifest['entries']), fn (mixed $entry): bool => is_string($entry) && str_starts_with($entry, 'files/'))),
            'migrations' => count($ran),
            'compatible' => $missing === [] && $extra === [],
            'missing_migrations' => $missing,
            'extra_migrations' => $extra,
            'app_key_matches' => hash_equals(BackupKeys::appKeyFingerprint(), (string) ($manifest['app_key_fingerprint'] ?? '')),
        ];
    }

    /**
     * @param  array{schema_version: string, compatible: bool, missing_migrations: list<string>, extra_migrations: list<string>}  $description
     */
    private function assertCompatible(array $description): void
    {
        if ($description['compatible']) {
            return;
        }

        throw new PanelBackupFailed($description['missing_migrations'] !== []
            ? 'This backup comes from a newer database schema (:version) than this panel has. Install Proxmotion :version, restore the backup, then upgrade.'
            : 'This backup comes from an older database schema (:version). Install Proxmotion :version, restore the backup there, then upgrade.', ['version' => $description['schema_version']]);
    }

    /**
     * @return list<string>
     */
    private function sortedRan(): array
    {
        return $this->sorted((new DatabaseDump)->ranMigrations());
    }

    /**
     * @param  array<mixed>  $migrations
     * @return list<string>
     */
    private function sorted(array $migrations): array
    {
        $names = array_values(array_unique(array_filter($migrations, is_string(...))));
        sort($names);

        return $names;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function keptRows(): array
    {
        $kept = [];

        foreach (DatabaseDump::KEPT as $table) {
            $kept[$table] = DB::getSchemaBuilder()->hasTable($table)
                ? array_values(DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())
                : [];
        }

        return $kept;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $kept
     */
    private function putBack(array $kept): void
    {
        DB::transaction(function () use ($kept): void {
            foreach ($kept as $table => $rows) {
                // Rows of a newer release may have columns this schema does not.
                $columns = array_flip(DB::getSchemaBuilder()->getColumnListing($table));
                DB::table($table)->delete();

                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table($table)->insert(array_map(fn (array $row): array => array_intersect_key($row, $columns), $chunk));
                }
            }
        });
    }

    /**
     * The kept rows of a restore that stopped between dropping the tables and
     * putting them back, or null. A file left after that is only removed.
     *
     * @return array<string, list<array<string, mixed>>>|null
     */
    private function interruptedKeptRows(): ?array
    {
        if (! is_file($this->keptRowsPath())) {
            return null;
        }

        foreach (DatabaseDump::KEPT as $table) {
            if (DB::getSchemaBuilder()->hasTable($table) && DB::table($table)->exists()) {
                File::delete($this->keptRowsPath());

                return null;
            }
        }

        /** @var array<string, list<array<string, mixed>>> $rows */
        $rows = json_decode(File::get($this->keptRowsPath()), true, flags: JSON_THROW_ON_ERROR);

        // A table this release does not know stays out.
        return array_intersect_key($rows, array_flip(DatabaseDump::KEPT));
    }

    private function keptRowsPath(): string
    {
        return PanelBackupStore::directory().'/kept-rows.json';
    }

    private function restoreFiles(string $files): void
    {
        foreach ($this->archive->fileRoots() as $name => $root) {
            $old = $root.'.before-restore-'.Str::random(8);

            if (is_dir($root)) {
                File::moveDirectory($root, $old);
            }

            if (is_dir($files.'/'.$name)) {
                File::ensureDirectoryExists(dirname($root));
                File::copyDirectory($files.'/'.$name, $root);
            } else {
                File::ensureDirectoryExists($root);
            }

            File::deleteDirectory($old);
        }
    }

    private function lock(): Lock
    {
        $lock = Cache::lock(self::LOCK, 7200);

        if (! $lock->get()) {
            throw new PanelBackupFailed('Another panel backup or restore is running. Try again once it has finished.');
        }

        return $lock;
    }

    private function fail(PanelBackup $backup, Throwable $error): void
    {
        app(OperationErrors::class)->panelBackupFailed($backup, 'create', $error);

        if (! $error instanceof PanelBackupFailed) {
            report($error);
        }

        $backup->forceFill(['status' => 'failed', 'error' => $this->error($error), 'finished_at' => now()])->save();

        if (in_array($backup->kind, ['scheduled', 'pre_update'], true)) {
            app(AdminNotifier::class)->panelBackupFailed($backup);
        }
    }

    /**
     * @return array{key: string, replace: array<string, string|int>}
     */
    private function error(Throwable $error): array
    {
        return $error instanceof PanelBackupFailed
            ? $error->toError()
            : ['key' => 'The backup failed: :error', 'replace' => ['error' => Str::limit($error->getMessage(), 300)]];
    }
}
