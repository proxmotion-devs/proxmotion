<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use Illuminate\Support\Str;

/**
 * What this process is doing, so a failure nobody handled is recorded as a
 * failed job, command or request. One correlation id per job, command or
 * request ties its errors to the application log (docs/adr/0073 §3).
 */
final class ErrorContext
{
    private static ?string $job = null;

    private static ?string $command = null;

    private static ?string $correlation = null;

    public static function startJob(string $job): void
    {
        self::$job = $job;
        self::$correlation = null;
    }

    public static function endJob(): void
    {
        self::$job = null;
        self::$correlation = null;
    }

    public static function startCommand(?string $command): void
    {
        self::$command = $command;
    }

    public static function job(): ?string
    {
        return self::$job;
    }

    public static function command(): ?string
    {
        return self::$command;
    }

    public static function correlation(): string
    {
        // A request keeps its own: one PHP process may serve several (Octane, tests).
        if (self::$job === null && app()->bound('request') && request()->route() !== null) {
            $id = request()->attributes->get('error_correlation');

            if (! is_string($id)) {
                request()->attributes->set('error_correlation', $id = (string) Str::uuid());
            }

            return $id;
        }

        return self::$correlation ??= (string) Str::uuid();
    }
}
