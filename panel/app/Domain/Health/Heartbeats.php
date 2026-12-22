<?php

declare(strict_types=1);

namespace App\Domain\Health;

use Illuminate\Support\Facades\Cache;

/**
 * When the scheduler and the queue worker last showed that they run (docs/adr/0072 §4).
 * The scheduler queues the worker's heartbeat, so without a scheduler nothing
 * can be said about the worker.
 */
final class Heartbeats
{
    /** Older than this, a heartbeat counts as missed. */
    public const int FRESH_SECONDS = 180;

    private const string RESUMED = 'health:scheduler_resumed';

    public static function beat(string $component): void
    {
        $now = (int) now()->timestamp;

        // The worker's next heartbeat has yet to pass through the queue.
        if ($component === 'scheduler' && ! self::fresh('scheduler')) {
            Cache::put(self::RESUMED, $now, 600);
        }

        Cache::put('health:'.$component, $now, 600);
    }

    public static function last(string $component): ?int
    {
        return self::seconds('health:'.$component);
    }

    public static function fresh(string $component): bool
    {
        return self::recent('health:'.$component);
    }

    /** Whether the scheduler has run long enough for the worker's heartbeats to count. */
    public static function workerIsJudged(): bool
    {
        return self::fresh('scheduler') && ! self::recent(self::RESUMED);
    }

    private static function recent(string $key): bool
    {
        $stamp = self::seconds($key);

        // A clock set right since then may put the last heartbeat a little into the future.
        return $stamp !== null && abs((int) now()->timestamp - $stamp) <= self::FRESH_SECONDS;
    }

    private static function seconds(string $key): ?int
    {
        $stamp = Cache::get($key);

        // Redis gives numbers back as strings.
        return is_numeric($stamp) ? (int) $stamp : null;
    }
}
