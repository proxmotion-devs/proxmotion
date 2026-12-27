<?php

declare(strict_types=1);

namespace App\Enums;

/** What the daily capacity history follows (docs/adr/0094). */
enum CapacityResource: string
{
    /** MiB booked by servers on a node, against its memory after over-commit. */
    case Memory = 'memory';

    /** vCPU cores booked on a node, against its cores after over-commit. */
    case Cpu = 'cpu';

    /** MiB of disks booked on a storage, against its size after over-commit. */
    case DiskBooked = 'disk_booked';

    /** MiB Proxmox reports as used on a storage, against its size. */
    case DiskUsed = 'disk_used';

    /** Addresses of an IPv4 pool that are assigned, held or reserved. */
    case Addresses = 'addresses';

    /** Admin label (English key). */
    public function label(): string
    {
        return match ($this) {
            self::Memory => 'Memory booked',
            self::Cpu => 'vCPU booked',
            self::DiskBooked => 'Disk booked',
            self::DiskUsed => 'Used on Proxmox',
            self::Addresses => 'IPv4 addresses',
        };
    }
}
