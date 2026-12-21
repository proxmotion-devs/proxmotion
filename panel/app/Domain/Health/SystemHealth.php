<?php

declare(strict_types=1);

namespace App\Domain\Health;

final class SystemHealth
{
    public function __construct(private HealthSource $source) {}

    /** @return list<HealthCheck> */
    public function checks(): array
    {
        return $this->source->checks();
    }
}
