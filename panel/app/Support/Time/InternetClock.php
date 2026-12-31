<?php

declare(strict_types=1);

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The panel's time, corrected with internet time (docs/adr/0077).
 *
 * `clock:measure` notes how far this host's clock is off; from then on now()
 * answers the real time everywhere in the panel, whatever the host's clock
 * says. The note also holds the host's steady clock, which nobody can set:
 * once both clocks no longer moved on by the same time, somebody set the host's
 * clock or the machine slept, and the note counts no more until the next
 * measurement (the scheduler takes it within a minute).
 */
final class InternetClock
{
    /** Below this the host's clock is right: internet time is only known to about half a second. */
    public const int TOLERANCE_MS = 2000;

    /** How far the two clocks of the host may drift apart before the note is dropped. */
    private const int STEP_MS = 1000;

    /** Without internet the last note is still better than a wrong clock, for a while. */
    private const int KEPT_MS = 86_400_000;

    /** @var array{offset_ms: int, wall_ms: float, steady_ms: float, source: string}|null */
    private static ?array $note = null;

    private static float $readAt = 0.0;

    /**
     * Correct every now() of this process. Carbon calls this its test clock;
     * it is the only place that all of now(), Carbon::now() and Laravel's own
     * expiry times (queues, cache, signed links) read.
     */
    public static function install(): void
    {
        Carbon::setTestNow(static function (): CarbonImmutable {
            // Read here: the time Carbon offers is wrong for now() with a time zone of its own.
            $host = CarbonImmutable::instance(new DateTimeImmutable('now'));
            $offset = self::offsetMs();

            return $offset === 0 ? $host : $host->addMilliseconds($offset);
        });
    }

    /** What to add to the host's clock, in milliseconds; 0 while it is right or not known to be wrong. */
    public static function offsetMs(): int
    {
        $note = self::note();

        return $note === null || abs($note['offset_ms']) < self::TOLERANCE_MS ? 0 : $note['offset_ms'];
    }

    /**
     * The latest measurement that still holds.
     *
     * @return array{offset_ms: int, wall_ms: float, steady_ms: float, source: string}|null
     */
    public static function note(): ?array
    {
        $steady = self::steadyMs();

        // Read the file at most once a second; long-running workers see new measurements.
        if (self::$readAt === 0.0 || $steady - self::$readAt > 1000) {
            self::$note = self::read();
            // A new measurement may have been published after the cache check.
            // Compare it with the steady clock at the end of the read.
            $steady = self::steadyMs();
            self::$readAt = $steady;
        }

        $note = self::$note;

        if ($note === null) {
            return null;
        }

        $passed = $steady - $note['steady_ms'];

        return $passed < 0 || $passed > self::KEPT_MS || abs(self::wallMs() - $note['wall_ms'] - $passed) > self::STEP_MS ? null : $note;
    }

    /** Seconds since the latest measurement that still holds. */
    public static function age(): ?int
    {
        $note = self::note();

        return $note === null ? null : (int) ((self::steadyMs() - $note['steady_ms']) / 1000);
    }

    public static function record(int $offsetMs, string $source): void
    {
        $file = self::file();
        $temporary = $file.'.'.bin2hex(random_bytes(6));

        // Written beside it and moved into place: a reader never sees half a file.
        if (file_put_contents($temporary, json_encode([
            'offset_ms' => $offsetMs,
            'wall_ms' => self::wallMs(),
            'steady_ms' => self::steadyMs(),
            'source' => $source,
        ], JSON_THROW_ON_ERROR)) === false || ! rename($temporary, $file)) {
            @unlink($temporary);
        }

        self::forget();
    }

    /** Back to the host's own clock: internet time was switched off. */
    public static function erase(): void
    {
        @unlink(self::file());
        self::forget();
    }

    /** Read the file again at the next now(). */
    public static function forget(): void
    {
        self::$note = null;
        self::$readAt = 0.0;
    }

    public static function file(): string
    {
        return storage_path('framework/internet-clock.json');
    }

    public static function wallMs(): float
    {
        return microtime(true) * 1000;
    }

    private static function steadyMs(): float
    {
        return hrtime(true) / 1_000_000;
    }

    /** @return array{offset_ms: int, wall_ms: float, steady_ms: float, source: string}|null */
    private static function read(): ?array
    {
        try {
            $content = @file_get_contents(self::file());
            $data = is_string($content) ? json_decode($content, true) : null;
        } catch (Throwable) {
            return null;
        }

        if (! is_array($data) || ! is_int($data['offset_ms'] ?? null) || ! is_numeric($data['wall_ms'] ?? null) || ! is_numeric($data['steady_ms'] ?? null)) {
            return null;
        }

        return [
            'offset_ms' => $data['offset_ms'],
            'wall_ms' => (float) $data['wall_ms'],
            'steady_ms' => (float) $data['steady_ms'],
            'source' => is_string($data['source'] ?? null) ? $data['source'] : '',
        ];
    }
}
