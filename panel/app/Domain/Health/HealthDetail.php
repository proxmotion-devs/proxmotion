<?php

declare(strict_types=1);

namespace App\Domain\Health;

/**
 * One more fact of a check: the label is an English key, the value is shown as
 * it is. Never a path, address, credential or message of an exception.
 */
final readonly class HealthDetail
{
    public function __construct(
        public string $label,
        public string $value,
        /** The value is a time (ISO 8601). */
        public bool $date = false,
    ) {}
}
