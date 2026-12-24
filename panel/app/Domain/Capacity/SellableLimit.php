<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

/** What keeps one more server of a package from being placed. */
enum SellableLimit: string
{
    case Cpu = 'cpu';
    case Memory = 'memory';
    case Slots = 'slots';
    case Disk = 'disk';
    case Addresses = 'addresses';
    case Offline = 'offline';
    case Maintenance = 'maintenance';
    case Firewall = 'firewall';
    case Template = 'template';
    case Network = 'network';
    case Lxc = 'lxc';
    case NoNodes = 'no_nodes';

    /** Admin label (English key). */
    public function label(): string
    {
        return match ($this) {
            self::Cpu => 'CPU cores',
            self::Memory => 'Memory',
            self::Slots => 'Max. servers of the node',
            self::Disk => 'Storage',
            self::Addresses => 'Free IP addresses',
            self::Offline => 'The node is not online',
            self::Maintenance => 'The node is in maintenance',
            self::Firewall => 'The cluster\'s firewall is off',
            self::Template => 'No OS template the package may use',
            self::Network => 'No IP pool on a bridge of the node',
            self::Lxc => 'LXC is not enabled on the node',
            self::NoNodes => 'No node takes this package',
        };
    }
}
