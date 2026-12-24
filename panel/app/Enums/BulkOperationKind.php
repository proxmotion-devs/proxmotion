<?php

declare(strict_types=1);

namespace App\Enums;

/** What a bulk operation does to each of its servers (docs/adr/0093). */
enum BulkOperationKind: string
{
    case Power = 'power';
    case Move = 'move';
    case MoveDisk = 'move_disk';
}
