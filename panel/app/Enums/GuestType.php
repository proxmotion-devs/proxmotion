<?php

declare(strict_types=1);

namespace App\Enums;

enum GuestType: string
{
    case Qemu = 'qemu';
    case Lxc = 'lxc';
}
