<?php

declare(strict_types=1);

namespace App\Enums;

/** scheduled → active → finished, or scheduled → cancelled (docs/adr/0100). */
enum MaintenanceWindowStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Finished = 'finished';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Scheduled, self::Active];
    }
}
