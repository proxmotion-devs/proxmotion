<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Models\BackupExport;
use RuntimeException;

/** A copy of a server's backup on a Windows or Samba share (docs/adr/0084). */
final readonly class SmbExport implements ExportDriver
{
    private SmbShare $share;

    private string $name;

    public function __construct(private BackupExport $export)
    {
        $this->share = app(SmbShare::class, ['config' => $export->target->config]);
        $this->name = $export->uuid.'.vma';
    }

    public function write(int $part, int $offset, $stream): void
    {
        $this->share->write($this->name, $offset, $stream);
    }

    public function complete(): void
    {
        // Each write closes the file. Only the verified row makes the copy downloadable.
    }

    public function open(): Archive
    {
        if ($this->share->size($this->name) !== $this->export->size_bytes) {
            throw new RuntimeException;
        }

        return new Archive($this->export->size_bytes, fn (int $offset, int $length): string => $this->share->read($this->name, $offset, $length));
    }

    public function remove(): void
    {
        $this->share->delete($this->name);
    }
}
