<?php

declare(strict_types=1);

namespace App\Enums;

/** Where one server of a bulk operation is (docs/adr/0093 §3). */
enum BulkItemStatus: string
{
    case Pending = 'pending';
    case Running = 'running';

    /** Its move failed and Proxmox has not said yet whether the VM was copied: its VMID and addresses stay held. */
    case Settling = 'settling';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function active(): array
    {
        return [self::Running, self::Settling];
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Pending, self::Running, self::Settling];
    }
}
