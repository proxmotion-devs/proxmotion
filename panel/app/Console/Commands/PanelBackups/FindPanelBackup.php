<?php

declare(strict_types=1);

namespace App\Console\Commands\PanelBackups;

use App\Models\PanelBackup;
use App\Models\PanelUpgrade;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the file name of the newest local backup of a kind whose database
 * has a given version's schema, for `proxmotion rollback` (docs/adr/0070 §1).
 * Prints nothing and exits 1 when there is none.
 */
#[Signature('panel-backups:find {--kind=pre_update : manual, scheduled, pre_update or pre_restore} {--schema-version= : The version whose database schema the backup holds}')]
#[Description('Find the newest local panel backup of a kind and schema version (docs/adr/0070)')]
class FindPanelBackup extends Command
{
    public function handle(): int
    {
        $version = $this->text('schema-version');
        $kind = $this->text('kind');
        $since = $kind === 'pre_update' && $version !== '' ? $this->lastUpgradeFrom($version) : null;

        $backup = PanelBackup::query()->succeeded()->where('kind', $kind)->latest('id')->get()
            ->first(fn (PanelBackup $backup): bool => $backup->hasFile()
                && ($version === '' || $this->schemaVersion($backup) === $version)
                && ($since === null || $backup->created_at?->gte($since) === true));

        if ($backup === null) {
            return self::FAILURE;
        }

        $this->line((string) $backup->file);

        return self::SUCCESS;
    }

    private function text(string $option): string
    {
        $value = $this->option($option);

        return is_string($value) ? $value : '';
    }

    /**
     * Rows from before schema versions were recorded have the code's version.
     */
    private function schemaVersion(PanelBackup $backup): string
    {
        $recorded = $backup->summary['schema_version'] ?? '';

        return $recorded !== '' ? $recorded : $backup->panel_version;
    }

    /**
     * When the last upgrade away from the version began: once the upgrade before
     * it had ended, so that the attempts it finished count too. An older backup
     * would lose what was changed between the two; the last upgrade took none of
     * its own when it ran no migrations.
     */
    private function lastUpgradeFrom(string $version): ?CarbonInterface
    {
        $succeeded = PanelUpgrade::query()->where('status', 'succeeded');
        $last = (clone $succeeded)->where('from_version', $version)->latest('id')->first();
        $before = $last === null ? null : (clone $succeeded)->where('id', '<', $last->id)->latest('id')->first();

        return $before === null ? null : $before->finished_at ?? $before->started_at;
    }
}
