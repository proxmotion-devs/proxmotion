<?php

declare(strict_types=1);

namespace App\Enums;

enum KernelFamily: string
{
    case Linux = 'linux';
    case Windows = 'windows';
    case FreeBsd = 'freebsd';

    public function vmPlatform(): OsPlatform
    {
        return $this === self::Windows ? OsPlatform::Windows : OsPlatform::Linux;
    }

    public static function fromVmPlatform(OsPlatform $platform): self
    {
        return $platform === OsPlatform::Windows ? self::Windows : self::Linux;
    }
}
