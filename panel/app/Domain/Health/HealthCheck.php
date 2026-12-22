<?php

declare(strict_types=1);

namespace App\Domain\Health;

final readonly class HealthCheck
{
    /**
     * @param  array<string, string|int|float>  $parameters
     * @param  list<HealthDetail>  $details
     */
    public function __construct(
        public string $key,
        public string $status,
        public string $message,
        public string $hint,
        public array $parameters = [],
        public ?string $observed_at = null,
        public ?string $guide = null,
        public array $details = [],
    ) {}
}
