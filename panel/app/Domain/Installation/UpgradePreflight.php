<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Domain\Extensions\Extensions;
use App\Domain\PanelBackups\BackupKeys;
use App\Enums\AppInstallationStatus;
use App\Enums\AppRunStatus;
use App\Enums\TaskStatus;
use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Models\PanelBackup;
use App\Models\Task;
use Illuminate\Database\Migrations\Migrator;
use Throwable;

/**
 * The panel's side of the checks before an upgrade (docs/adr/0069 §2). They
 * only inform: the host's `proxmotion upgrade` decides, and checks the
 * archive, the image and the host itself.
 *
 * @phpstan-type Check array{key: string, label: string, status: 'ok'|'warning'|'failed', message: string, replace: array<string, string>}
 */
final class UpgradePreflight
{
    public const int MIN_FREE_BYTES = 1024 ** 3;

    public function __construct(private Requirements $requirements, private Migrator $migrator, private Extensions $extensions) {}

    /**
     * @param  list<string>  $eligible  versions offered on the channel
     * @return list<Check>
     */
    public function check(?string $target, array $eligible): array
    {
        return [
            $this->target($target, $eligible),
            $this->requirements(),
            $this->migrations(),
            $this->disk(),
            $this->backup(),
            $this->operations(),
            $this->extensions($target),
        ];
    }

    /**
     * Whether the panel may start the upgrade itself. An extension that does not fit is
     * only named: it stops reading, and nothing may keep a fix from being installed.
     *
     * @param  list<Check>  $checks
     */
    public static function passed(array $checks): bool
    {
        return array_all($checks, fn (array $check): bool => $check['status'] === 'ok' || $check['key'] === 'extensions');
    }

    /**
     * @param  list<Check>  $checks
     */
    public static function failed(array $checks): bool
    {
        return in_array('failed', array_column($checks, 'status'), true);
    }

    /**
     * @param  'ok'|'warning'|'failed'  $status
     * @param  array<string, string|int>  $replace
     * @return Check
     */
    private function result(string $key, string $label, string $status, string $message, array $replace = []): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'message' => $message, 'replace' => array_map(strval(...), $replace)];
    }

    /**
     * @param  list<string>  $eligible
     * @return Check
     */
    private function target(?string $target, array $eligible): array
    {
        $current = (string) config('proxmotion.version');

        if ($target === null) {
            return $eligible === []
                ? $this->result('target', 'Target version', 'ok', 'Up to date: no newer version on this channel.')
                : $this->result('target', 'Target version', 'failed', 'Choose a target version.');
        }
        if (ReleaseCatalog::channel($target) === null || ! in_array($target, $eligible, true) || ! version_compare($target, $current, '>')) {
            return $this->result('target', 'Target version', 'failed', ':version is not a newer release on this channel.', ['version' => $target]);
        }

        return $this->result('target', 'Target version', 'ok', 'From :current to :version.', ['current' => $current, 'version' => $target]);
    }

    /** @return Check */
    private function requirements(): array
    {
        $missing = array_values(array_filter($this->requirements->check(), fn (Requirement $requirement) => $requirement->required && ! $requirement->passed));

        if ($missing === []) {
            return $this->result('requirements', 'Requirements', 'ok', 'Every requirement is met.');
        }

        return $this->result('requirements', 'Requirements', 'failed', 'Not met: :items', ['items' => implode(', ', array_map(fn (Requirement $requirement) => $requirement->label, $missing))]);
    }

    /** @return Check */
    private function migrations(): array
    {
        try {
            $files = array_keys($this->migrator->getMigrationFiles([...$this->migrator->paths(), database_path('migrations')]));
            $pending = $this->migrator->repositoryExists() ? count(array_diff($files, $this->migrator->getRepository()->getRan())) : count($files);
        } catch (Throwable $error) {
            report($error);

            return $this->result('migrations', 'Pending migrations', 'warning', 'The migrations could not be read.');
        }

        return $pending === 0
            ? $this->result('migrations', 'Pending migrations', 'ok', 'Every migration of this version has run.')
            : $this->result('migrations', 'Pending migrations', 'warning', ':count migrations of this version have not run: finish the earlier upgrade first.', ['count' => $pending]);
    }

    /** @return Check */
    private function disk(): array
    {
        $free = @disk_free_space(storage_path());
        if ($free === false) {
            return $this->result('disk', 'Disk space', 'warning', 'The free space could not be read.');
        }

        $newest = (int) PanelBackup::query()->succeeded()->latest('id')->value('size_bytes');
        $needed = max(self::MIN_FREE_BYTES, 3 * $newest);
        $replace = ['free' => $this->gib((int) $free), 'needed' => $this->gib($needed)];

        return $free >= $needed
            ? $this->result('disk', 'Disk space', 'ok', ':free GiB free under storage/.', $replace)
            : $this->result('disk', 'Disk space', 'failed', 'Only :free GiB free under storage/; at least :needed GiB is needed.', $replace);
    }

    /** @return Check */
    private function backup(): array
    {
        if (! BackupKeys::configured()) {
            return $this->result('backup', 'Panel backup', 'warning', 'No backup key is set, so the upgrade cannot back up the panel first.');
        }

        // One that still runs has not failed; it is counted with the running operations.
        $latest = PanelBackup::query()->where('status', '!=', 'running')->latest('id')->first();
        if ($latest === null) {
            return $this->result('backup', 'Panel backup', 'warning', 'There is no panel backup yet. Back up now before the upgrade.');
        }

        if ($latest->status !== 'succeeded') {
            return $this->result('backup', 'Panel backup', 'warning', 'The newest panel backup did not succeed. Back up now before the upgrade.');
        }
        $taken = $latest->finished_at ?? $latest->created_at;
        if ($taken === null || $taken->lt(now()->subDay())) {
            return $this->result('backup', 'Panel backup', 'warning', 'The newest panel backup is older than 24 hours. Back up now before the upgrade.');
        }
        if ($latest->verified_at === null) {
            return $this->result('backup', 'Panel backup', 'warning', 'A panel backup was taken :time, but it has not been checked yet. Check it before the upgrade.', ['time' => $taken->diffForHumans()]);
        }
        if (! $latest->verify_ok) {
            return $this->result('backup', 'Panel backup', 'warning', 'The newest panel backup did not pass its check. Back up now before the upgrade.');
        }

        return $this->result('backup', 'Panel backup', 'ok', 'The newest backup was checked :time.', ['time' => $latest->verified_at->diffForHumans()]);
    }

    /** @return Check */
    private function operations(): array
    {
        $count = Task::query()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->count()
            + PanelBackup::query()->where('status', 'running')->count()
            + AppInstallation::query()->whereIn('status', AppInstallationStatus::busy())->count()
            + AppRun::query()->whereIn('status', [AppRunStatus::Queued, AppRunStatus::Running])->count();

        return $count === 0
            ? $this->result('operations', 'Running operations', 'ok', 'Nothing is running.')
            : $this->result('operations', 'Running operations', 'warning', ':count operations are running. Maintenance mode pauses them; they continue after the upgrade.', ['count' => $count]);
    }

    /** @return Check */
    private function extensions(?string $target): array
    {
        $panel = $target ?? (string) config('proxmotion.version');
        ['installed' => $installed, 'unfit' => $unfit] = $this->extensions->unfitFor($panel);
        if ($unfit === []) {
            return $this->result('extensions', 'Extensions', 'ok', $installed === 0 ? 'No extensions are installed.' : 'Every installed extension fits.');
        }
        $updates = array_filter($unfit);
        $replace = ['version' => $panel, 'names' => implode(', ', array_keys($unfit))];

        return $updates === []
            ? $this->result('extensions', 'Extensions', 'warning', 'Not made for :version: :names. They read nothing until a version that fits is installed; their devices and history stay.', $replace)
            : $this->result('extensions', 'Extensions', 'warning', 'Not made for :version: :names. They read nothing until a version that fits is installed; their devices and history stay. The catalog has: :updates.',
                [...$replace, 'updates' => implode(', ', array_map(fn (string $name, string $version): string => "{$name} {$version}", array_keys($updates), $updates))]);
    }

    private function gib(int $bytes): string
    {
        return number_format($bytes / 1024 ** 3, 1, '.', '');
    }
}
