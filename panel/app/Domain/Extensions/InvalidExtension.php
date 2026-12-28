<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

use RuntimeException;

/** An extension the panel cannot use as it is written. */
final class InvalidExtension extends RuntimeException
{
    /** @param non-empty-list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
