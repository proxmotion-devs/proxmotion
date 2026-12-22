<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Jobs\RunServerTask;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether a queue worker is busy: the deployments run one, so its heartbeat,
 * a queued job, waits behind a long job although the worker is healthy
 * (docs/adr/0073 §2). A worker that dies during a job stops counting as busy
 * once no job may run that long.
 */
final class WorkerActivity
{
    private const string KEY = 'errors:worker_busy';

    public static function started(string $connection): void
    {
        self::mark($connection, RunServerTask::TIMEOUT + 60);
    }

    /**
     * A worker that has just finished a job is alive; its heartbeat is among the next.
     */
    public static function ended(string $connection): void
    {
        self::mark($connection, 180);
    }

    public static function busy(): bool
    {
        try {
            return Cache::has(self::KEY);
        } catch (Throwable) {
            return false;
        }
    }

    private static function mark(string $connection, int $seconds): void
    {
        if (config("queue.connections.{$connection}.driver") === 'sync') {
            return;
        }

        try {
            Cache::put(self::KEY, true, $seconds);
        } catch (Throwable) {
            // Without the cache there is nothing to compare the heartbeat with either.
        }
    }
}
