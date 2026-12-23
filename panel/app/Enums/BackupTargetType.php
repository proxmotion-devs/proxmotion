<?php

declare(strict_types=1);

namespace App\Enums;

enum BackupTargetType: string
{
    case S3 = 's3';
    case Sftp = 'sftp';
    case Smb = 'smb';
    case Google = 'google';
}
