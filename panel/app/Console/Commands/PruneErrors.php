<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Settings\PanelSettings;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('errors:prune')]
#[Description('Delete old error samples, and errors not seen for longer than Panel settings keeps them (docs/adr/0073 §5)')]
class PruneErrors extends Command
{
    public function handle(): int
    {
        $samples = 0;
        $groups = 0;
        $sampleDays = max(1, (int) PanelSettings::get('error_sample_retention_days'));
        $groupDays = max($sampleDays, (int) PanelSettings::get('error_retention_days'));

        do {
            $ids = ErrorOccurrence::query()->where('occurred_at', '<', now()->subDays($sampleDays))->orderBy('id')->limit(1000)->pluck('id');
            $samples += $ids->isEmpty() ? 0 : ErrorOccurrence::query()->toBase()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        // Their samples and resolutions go with them.
        do {
            $ids = ErrorGroup::query()->where('last_seen_at', '<', now()->subDays($groupDays))->orderBy('id')->limit(1000)->pluck('id');
            $groups += $ids->isEmpty() ? 0 : ErrorGroup::query()->toBase()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        if ($samples + $groups > 0) {
            AuditLog::record('errors.pruned', null, null, ['samples' => $samples, 'errors' => $groups, 'sample_retention_days' => $sampleDays, 'retention_days' => $groupDays], source: 'scheduler');
        }

        $this->components->info("Deleted {$samples} samples and {$groups} errors.");

        return self::SUCCESS;
    }
}
