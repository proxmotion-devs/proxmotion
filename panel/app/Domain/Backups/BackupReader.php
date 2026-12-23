<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Models\Backup;
use App\Models\Storage;
use RuntimeException;

final class BackupReader
{
    public static function file(Backup $backup): ?string
    {
        $pattern = '~\A'.preg_quote($backup->storage, '~').':backup/(vzdump-qemu-'.$backup->vmid.'-\d{4}_\d{2}_\d{2}-\d{2}_\d{2}_\d{2}\.vma(?:\.(?:gz|lzo|zst))?)\z~';

        return preg_match($pattern, $backup->volume, $matches) === 1 ? $matches[1] : null;
    }

    public static function storage(Backup $backup): ?Storage
    {
        return $backup->node?->cluster_id === $backup->cluster_id
            ? $backup->node->storages->firstWhere('name', $backup->storage) : null;
    }

    public static function available(Backup $backup): bool
    {
        return self::exportable($backup) || self::onBackupServer($backup);
    }

    /** Whether it can be copied to a backup target: only a file that is read at any place. */
    public static function exportable(Backup $backup): bool
    {
        $storage = self::storage($backup);

        return $storage !== null && $storage->type !== 'pbs' && in_array($storage->reader, ['mount', 'sftp', 'smb'], true)
            && self::file($backup) !== null && $backup->size_bytes > 0;
    }

    /** Whether it is read from a Proxmox Backup Server (docs/adr/0085). */
    public static function onBackupServer(Backup $backup): bool
    {
        $storage = self::storage($backup);

        return $storage !== null && $storage->type === 'pbs' && $storage->reader === 'pbs' && PbsBackup::time($backup) !== null;
    }

    public static function backupServer(Backup $backup): PbsBackup
    {
        if (! self::onBackupServer($backup)) {
            throw new RuntimeException;
        }

        return new PbsBackup(self::storage($backup)->reader_config ?? throw new RuntimeException, $backup->vmid, (int) PbsBackup::time($backup));
    }

    public static function open(Backup $backup): Archive
    {
        if (! self::exportable($backup)) {
            throw new RuntimeException;
        }
        $storage = self::storage($backup) ?? throw new RuntimeException;
        $config = $storage->reader_config ?? throw new RuntimeException;

        if ($storage->reader === 'smb') {
            $share = app(SmbShare::class, ['config' => $config]);
            $name = 'dump/'.self::file($backup);
            if ($share->size($name) !== (int) $backup->size_bytes) {
                throw new RuntimeException;
            }

            return new Archive((int) $backup->size_bytes, static fn (int $offset, int $length): string => $share->read($name, $offset, $length));
        }
        $base = $config['base'];
        $path = $base.'/dump/'.self::file($backup);
        $size = (int) $backup->size_bytes;

        if ($storage->reader === 'sftp') {
            $client = StorageConnection::sftp($config);
            StorageConnection::checkPath($client, $path);
            if ($client->filesize($path) !== $size) {
                throw new RuntimeException;
            }

            return new Archive($size, fn (int $offset, int $length) => $client->get($path, false, $offset, $length));
        }

        clearstatcache(true);
        if (! str_starts_with($base, '/') || realpath($base) !== $base || realpath($path) !== $path || ! is_file($path) || is_link($path)) {
            throw new RuntimeException;
        }
        $before = lstat($path);
        $stream = @fopen($path, 'rb');
        $stat = $stream ? fstat($stream) : false;
        if (! $stat || ! $before || $before['ino'] !== $stat['ino'] || $before['dev'] !== $stat['dev'] || $stat['size'] !== $size) {
            throw new RuntimeException;
        }

        return new Archive($size, static function (int $offset, int $length) use ($stream) {
            return fseek($stream, $offset) === 0 ? fread($stream, max(1, $length)) : false;
        });
    }
}
