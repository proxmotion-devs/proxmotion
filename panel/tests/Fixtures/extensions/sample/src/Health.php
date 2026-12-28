<?php

declare(strict_types=1);

namespace Example\Sensors;

final class Health
{
    /** @param array<string, mixed> $item */
    public static function of(array $item): string
    {
        return match ($item['Status']['Health'] ?? null) {
            'OK' => 'ok',
            'Warning' => 'warning',
            'Critical' => 'critical',
            default => 'unknown',
        };
    }
}
