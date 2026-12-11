<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Infrastructure\TemplateCopier;
use App\Models\TemplateCopy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Advances a template copy (TemplateCopier) and queues itself again while a
 * Proxmox task of it runs, so no worker waits on a disk copy.
 */
class CopyTemplate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Longer than a failed copy's cleanup (three waits of
     * TemplateCopier::CLEANUP_SECONDS) and shorter than the queue's retry_after.
     */
    public int $timeout = 900;

    public function __construct(public int $copyId) {}

    public function handle(TemplateCopier $copier): void
    {
        $copy = TemplateCopy::query()->find($this->copyId);

        if ($copy === null) {
            return;
        }

        $delay = $copier->advance($copy);

        if ($delay !== null) {
            self::dispatch($this->copyId)->delay($delay);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $copy = TemplateCopy::query()->find($this->copyId);

        if ($copy !== null && $copy->status->isBusy()) {
            app(TemplateCopier::class)->fail($copy, $exception?->getMessage() ?? 'The copy job failed.');
        }
    }
}
