<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Models\PanelUpgrade;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Records the runs of proxmotion:upgrade that change something
 * (docs/adr/0069 §3): a new version or pending migrations. The upgrade that
 * creates the table is recorded once its migrations ran. Recording never
 * fails an upgrade.
 */
final class UpgradeHistory
{
    private ?PanelUpgrade $upgrade = null;

    private ?string $from = null;

    private int $migrations = 0;

    private ?string $backup = null;

    private bool $relevant = false;

    private ?string $startedAt = null;

    public function start(int $pendingMigrations, ?string $backupUuid): void
    {
        try {
            $to = (string) config('proxmotion.version');
            $this->from = $pendingMigrations > 0 ? self::previousVersion() : self::lastVersion();
            $this->migrations = $pendingMigrations;
            $this->backup = $backupUuid;
            $this->relevant = $pendingMigrations > 0 || ($this->from !== null && $this->from !== $to);
            $this->startedAt = now()->toIso8601String();

            if ($this->relevant && Schema::hasTable('panel_upgrades')) {
                $this->upgrade = $this->row('running');
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    public function finish(bool $succeeded, ?string $error = null): void
    {
        if (! $this->relevant) {
            return;
        }

        try {
            if ($this->upgrade === null && Schema::hasTable('panel_upgrades')) {
                $this->upgrade = $this->row('running');
            }

            $this->upgrade?->forceFill(['status' => $succeeded ? 'succeeded' : 'failed', 'error' => $error, 'finished_at' => now()])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The version whose schema the database has while migrations are pending:
     * the installed one before this code. A record that already names this
     * version is older than a rollback or was made by the new code before it
     * migrated, so the version before it counts.
     */
    public static function previousVersion(): ?string
    {
        $current = (string) config('proxmotion.version');
        $last = self::lastVersion();

        if ($last !== null && $last !== $current) {
            return $last;
        }

        $from = self::lastUpgrade()?->from_version;

        if ($last !== null && is_string($from) && $from !== $current) {
            return $from;
        }

        foreach (self::seen() as $seen) {
            if ($seen['version'] !== $current) {
                return $seen['version'];
            }
        }

        return null;
    }

    /**
     * The version last known to run here: from the last upgrade, or from the
     * versions installations, upgrades and update checks recorded.
     */
    private static function lastVersion(): ?string
    {
        $upgrade = self::lastUpgrade();
        $seen = self::seen()[0] ?? null;

        if ($upgrade === null || ($seen !== null && Carbon::parse($seen['seen'])->gt($upgrade->started_at))) {
            return $seen['version'] ?? null;
        }

        return $upgrade->to_version;
    }

    private static function lastUpgrade(): ?PanelUpgrade
    {
        return Schema::hasTable('panel_upgrades')
            ? PanelUpgrade::query()->where('status', 'succeeded')->latest('id')->first()
            : null;
    }

    /**
     * @return list<array{version: string, seen: string}> the newest first
     */
    private static function seen(): array
    {
        $raw = Storage::disk('local')->get('panel-updates.json');
        $state = is_string($raw) ? json_decode($raw, true) : null;
        $history = is_array($state) && is_array($state['history'] ?? null) ? $state['history'] : [];

        /** @var list<array{version: string, seen: string}> */
        return array_values(array_filter(
            $history,
            fn (mixed $seen): bool => is_array($seen) && is_string($seen['version'] ?? null) && is_string($seen['seen'] ?? null),
        ));
    }

    private function row(string $status): PanelUpgrade
    {
        $upgrade = new PanelUpgrade;
        $upgrade->forceFill([
            'from_version' => $this->from,
            'to_version' => (string) config('proxmotion.version'),
            'status' => $status,
            'migrations' => $this->migrations,
            'backup_uuid' => $this->backup,
            'started_at' => $this->startedAt ?? now(),
        ])->save();

        return $upgrade;
    }
}
