<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Models\PanelUpgrade;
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
            $this->from = $this->previousVersion();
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
     * The version this installation last upgraded to, else the last other
     * version the update check saw it run.
     */
    public static function previousVersion(): ?string
    {
        if (Schema::hasTable('panel_upgrades')) {
            $last = PanelUpgrade::query()->where('status', 'succeeded')->latest('id')->value('to_version');

            if (is_string($last)) {
                return $last;
            }
        }

        $raw = Storage::disk('local')->get('panel-updates.json');
        $state = is_string($raw) ? json_decode($raw, true) : null;
        $current = (string) config('proxmotion.version');

        foreach (is_array($state) && is_array($state['history'] ?? null) ? $state['history'] : [] as $seen) {
            if (is_array($seen) && is_string($seen['version'] ?? null) && $seen['version'] !== $current) {
                return $seen['version'];
            }
        }

        return null;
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
