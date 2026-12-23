<?php

declare(strict_types=1);

namespace App\Domain\Google;

use RuntimeException;

/**
 * Google did not do what was asked (docs/adr/0083). Its message never holds a
 * token or an address: upload addresses are credentials of their own.
 */
final class DriveFailed extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $reason = '')
    {
        parent::__construct($message);
    }
}
