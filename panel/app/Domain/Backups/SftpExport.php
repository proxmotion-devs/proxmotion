<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Models\BackupExport;
use phpseclib3\Net\SFTP;
use RuntimeException;

final readonly class SftpExport implements ExportDriver
{
    private SFTP $client;

    private string $path;

    public function __construct(private BackupExport $export)
    {
        $config = $export->target->config;
        $this->client = StorageConnection::sftp($config);
        StorageConnection::checkPath($this->client, $config['base'], true);
        $this->path = $config['base'].'/'.$export->uuid.'.vma';
        if ($this->client->lstat($this->path) !== false) {
            StorageConnection::checkPath($this->client, $this->path);
        }
    }

    public function write(int $part, int $offset, $stream): void
    {
        if (! $this->client->put($this->path, $stream, SFTP::SOURCE_LOCAL_FILE, $offset, 0)) {
            throw new RuntimeException;
        }
    }

    public function complete(): void
    {
        // Each put closes its handle. Only the verified row makes the object downloadable.
    }

    public function open(): Archive
    {
        if ($this->client->filesize($this->path) !== $this->export->size_bytes) {
            throw new RuntimeException;
        }

        return new Archive($this->export->size_bytes, fn (int $offset, int $length) => $this->client->get($this->path, false, $offset, $length));
    }

    public function remove(): void
    {
        if (! $this->client->delete($this->path, false)) {
            $files = $this->client->nlist(dirname($this->path));
            if (! is_array($files) || in_array(basename($this->path), $files, true)) {
                throw new RuntimeException;
            }
        }
    }
}
