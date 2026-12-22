<?php

declare(strict_types=1);

namespace App\Jobs\PanelBackups;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lets the Panel backups page show an operation from the click on: a job that
 * waits for a worker has no row yet, and a check or a restore test never has
 * one of its own while it runs.
 */
trait ShowsPendingWork
{
    public ?string $ticket = null;

    /** Queue the job and show it as waiting. */
    public function start(): void
    {
        $this->ticket = (string) Str::uuid();
        $this->show('queued');

        try {
            dispatch($this);
        } catch (Throwable $error) {
            // Nothing was queued: the page must not wait for it.
            $this->clear();

            throw $error;
        }
    }

    /** @return list<Closure> */
    public function middleware(): array
    {
        return [function (self $job, Closure $next): void {
            $job->show('running');

            try {
                $next($job);
            } finally {
                $job->clear();
            }
        }];
    }

    public function failed(?Throwable $error): void
    {
        $this->clear();
    }

    private function show(string $state): void
    {
        if ($this->ticket !== null && ($state === 'queued' || $this->isShown())) {
            // Gone by itself when the job is lost: no job may run longer.
            Cache::put(PendingWork::KEY, ['ticket' => $this->ticket, 'state' => $state], now()->addSeconds($this->timeout + 60));
        }
    }

    /** Only the latest operation is shown; an older one leaves its entry alone. */
    private function clear(): void
    {
        if ($this->isShown()) {
            Cache::forget(PendingWork::KEY);
        }
    }

    private function isShown(): bool
    {
        return $this->ticket !== null && (Cache::get(PendingWork::KEY)['ticket'] ?? null) === $this->ticket;
    }
}
