<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Backups\BackupExports;
use App\Models\BackupExport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CopyBackup implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 3;

    /** Then the worker is free for other jobs, e.g. power actions, before the copy goes on. */
    private const int SECONDS = 20;

    public function __construct(public int $id, private int $failures = 0) {}

    public function handle(BackupExports $exports): void
    {
        Cache::lock('backup-export:'.$this->id, 660)->get(function () use ($exports): void {
            $export = BackupExport::query()->whereIn('status', ['queued', 'running'])->find($this->id);
            if (! $export) {
                return;
            }
            for ($i = 0; $i < 2; $i++) {
                $slot = Cache::lock("backup-copy:{$i}", 660);
                if (! $slot->get()) {
                    continue;
                }
                $failures = 0;
                try {
                    $exports->run($export, (float) config('proxmotion.backups.copy_seconds', self::SECONDS));
                } catch (Throwable $e) {
                    // Only where it failed: a message could repeat the provider's answer.
                    Log::warning('A backup copy stopped.', ['export' => $export->uuid, 'exception' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
                    $export->refresh();
                    if ($export->status === 'completed') {
                        return;
                    }
                    if ($this->failures >= 2) {
                        $exports->fail($export);

                        return;
                    }
                    $failures = $this->failures + 1;
                } finally {
                    $slot->release();
                }
                if ($export->status !== 'completed') {
                    self::dispatch($this->id, $failures)->delay($failures ? 30 : 1);
                }

                return;
            }
            self::dispatch($this->id, $this->failures)->delay(15);
        });
    }
}
