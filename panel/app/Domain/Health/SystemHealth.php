<?php

declare(strict_types=1);

namespace App\Domain\Health;

final class SystemHealth
{
    /** What needs attention first; checks of one status keep their order. */
    private const array ORDER = ['critical' => 0, 'warning' => 1, 'unknown' => 2, 'ok' => 3, 'disabled' => 4];

    public function __construct(private HealthSource $source) {}

    /** @return list<HealthCheck> */
    public function checks(): array
    {
        $checks = $this->source->checks();
        usort($checks, fn (HealthCheck $a, HealthCheck $b): int => (self::ORDER[$a->status] ?? 2) <=> (self::ORDER[$b->status] ?? 2));

        return $checks;
    }
}
