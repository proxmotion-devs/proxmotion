<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * running ⇄ paused → cancelled | finished. A cancelled operation starts
 * nothing more; what already runs ends by itself (docs/adr/0093 §4).
 */
enum BulkOperationStatus: string
{
    case Running = 'running';
    case Paused = 'paused';
    case Cancelled = 'cancelled';
    case Finished = 'finished';
}
