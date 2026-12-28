<?php

declare(strict_types=1);

namespace App\Enums;

enum NodePoolKind: string
{
    case Directory = 'directory';
    case Lvm = 'lvm';
    case LvmThin = 'lvmthin';
    case Zfs = 'zfs';
}
