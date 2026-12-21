<?php

declare(strict_types=1);

namespace App\Domain\Health;

interface HealthSource
{
    /** @return list<HealthCheck> */
    public function checks(): array;
}
