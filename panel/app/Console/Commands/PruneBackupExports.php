<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Backups\BackupExports;
use App\Models\BackupExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class PruneBackupExports extends Command
{
    protected $signature = 'backups:prune-exports';

    protected $description = 'Remove expired copies and abandoned backup transfers';

    public function handle(BackupExports $exports): void
    {
        DB::table('backup_downloads')->where('expires_at', '<=', now())->whereNull('pinned_until')->orWhere('pinned_until', '<=', now())->delete();
        // One group, or paging by id would apply to the last condition only and never get past copies that cannot be removed.
        BackupExport::query()->where(fn ($group) => $group
            ->where(fn ($q) => $q->where('status', 'completed')->where('expires_at', '<=', now()))
            ->orWhere(fn ($q) => $q->where('status', 'failed')->whereNotNull('checkpoint'))
            ->orWhere(fn ($q) => $q->whereIn('status', ['queued', 'running'])->where('updated_at', '<', now()->subHours(2))))
            ->eachById(function (BackupExport $export) use ($exports): void {
                Cache::lock('backup-export:'.$export->id, 660)->get(function () use ($export, $exports): void {
                    $export->refresh();
                    if (in_array($export->status, ['queued', 'running'], true)) {
                        if ($export->updated_at?->lt(now()->subHours(2))) {
                            $exports->fail($export);
                        }
                    } elseif ($export->status === 'failed' || $this->expiredAndIdle($export)) {
                        $exports->clean($export);
                    }
                });
            });
    }

    private function expiredAndIdle(BackupExport $export): bool
    {
        // Wait for any redemption that checked the expiry just before it elapsed.
        // Subsequent redemptions will be refused. Do remote I/O outside the lock.
        return DB::transaction(function () use ($export): bool {
            $copy = BackupExport::query()->lockForUpdate()->findOrFail($export->id);

            return $copy->status === 'completed' && $copy->expires_at?->isPast()
                && ! DB::table('backup_downloads')->where('backup_export_id', $copy->id)->where('pinned_until', '>', now())->exists();
        });
    }
}
