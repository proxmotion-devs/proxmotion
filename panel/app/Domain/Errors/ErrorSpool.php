<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use Throwable;

/**
 * Errors that could not reach the database wait here, on the panel's own
 * disk, until errors:collect records them (docs/adr/0073 §1). Bounded: once
 * it is full, only how many were lost is counted.
 */
final class ErrorSpool
{
    private const int MAX_BYTES = 2 * 1024 * 1024;

    public static function directory(): string
    {
        return storage_path('app/private/error-spool');
    }

    public function append(ErrorEvent $event): void
    {
        try {
            $this->locked(function () use ($event): void {
                $file = self::directory().'/events.jsonl';
                clearstatcache(true, $file);

                if (is_file($file) && (int) filesize($file) > self::MAX_BYTES) {
                    $dropped = self::directory().'/dropped';
                    file_put_contents($dropped, (string) ((is_file($dropped) ? (int) file_get_contents($dropped) : 0) + 1));

                    return;
                }

                file_put_contents($file, $event->toJson()."\n", FILE_APPEND);
                @chmod($file, 0660);
            });
        } catch (Throwable) {
            // Neither the database nor the disk takes it: the application log still has the failure.
        }
    }

    /**
     * Hands every waiting event to $store; those it throws on wait again.
     *
     * @param  callable(ErrorEvent): void  $store
     * @return array{replayed: int, dropped: int}
     */
    public function replay(callable $store): array
    {
        $file = self::directory().'/events.jsonl';
        $counter = self::directory().'/dropped';

        if (! is_file($file) && ! is_file($counter)) {
            return ['replayed' => 0, 'dropped' => 0];
        }

        [$lines, $dropped] = $this->locked(function () use ($file, $counter): array {
            $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            $dropped = is_file($counter) ? (int) file_get_contents($counter) : 0;
            @unlink($file);
            @unlink($counter);

            return [$lines, $dropped];
        });

        $replayed = 0;

        foreach ($lines as $line) {
            $event = ErrorEvent::fromJson($line);

            if ($event === null) {
                continue;
            }

            try {
                $store($event);
                $replayed++;
            } catch (Throwable) {
                $this->append($event);
            }
        }

        return ['replayed' => $replayed, 'dropped' => $dropped];
    }

    /** Counts errors again whose count could not be recorded either. */
    public function keepDropped(int $count): void
    {
        try {
            $this->locked(function () use ($count): void {
                $counter = self::directory().'/dropped';
                file_put_contents($counter, (string) ((is_file($counter) ? (int) file_get_contents($counter) : 0) + $count));
            });
        } catch (Throwable) {
            // As in append().
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        if (! is_dir(self::directory()) && ! @mkdir(self::directory(), 0770, true) && ! is_dir(self::directory())) {
            throw new \RuntimeException('The error spool directory could not be created.');
        }

        $handle = fopen(self::directory().'/.lock', 'c');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new \RuntimeException('The error spool could not be locked.');
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
