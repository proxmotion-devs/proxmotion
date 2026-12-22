<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use RuntimeException;

final class TransferUnavailable extends RuntimeException
{
    public function __construct(public readonly string $error = 'backup_export_unavailable', public readonly int $status = 422)
    {
        parent::__construct($error);
    }
}
