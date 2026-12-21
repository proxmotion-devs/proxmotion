<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Settings\PanelSettings;
use App\Models\AuditLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('audit:prune')]
#[Description('Delete activity log entries older than Keep the activity log for, and record how many (docs/adr/0067 §5.6)')]
class PruneAuditLog extends Command
{
    public function handle(): int
    {
        $days = max(30, (int) PanelSettings::get('audit_retention_days'));
        $before = now()->subDays($days);
        $deleted = 0;

        // Through the query builder: the model itself refuses deletes.
        do {
            $ids = AuditLog::query()->where('created_at', '<', $before)->orderBy('id')->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : AuditLog::query()->toBase()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        if ($deleted > 0) {
            AuditLog::record('audit.pruned', null, null, ['deleted' => $deleted, 'retention_days' => $days, 'before' => $before->toIso8601String()], source: 'scheduler');
        }

        $this->components->info("Deleted {$deleted} activity log entries older than {$days} days.");

        return self::SUCCESS;
    }
}
