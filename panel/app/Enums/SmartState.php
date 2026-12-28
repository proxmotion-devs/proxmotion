<?php

declare(strict_types=1);

namespace App\Enums;

/** Whether a disk's SMART data could be read (docs/adr/0101). */
enum SmartState: string
{
    case Read = 'read';
    /** The disk gives none: virtual, USB or behind a RAID controller. */
    case Unsupported = 'unsupported';
    /** The disk should give some, but asking for it failed. */
    case Failed = 'failed';
}
