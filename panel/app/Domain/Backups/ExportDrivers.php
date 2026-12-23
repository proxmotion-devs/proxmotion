<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Enums\BackupTargetType;
use App\Models\BackupExport;

class ExportDrivers
{
    public function for(BackupExport $export): ExportDriver
    {
        return match ($export->target->type) {
            BackupTargetType::S3 => new S3Export($export),
            BackupTargetType::Sftp => new SftpExport($export),
            BackupTargetType::Smb => new SmbExport($export),
            BackupTargetType::Google => new GoogleDriveExport($export),
        };
    }
}
