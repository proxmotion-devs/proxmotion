<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Domain\Google\GoogleDrive;
use App\Models\BackupExport;
use RuntimeException;

/** A copy of a server's backup in Google Drive (docs/adr/0083). */
final class GoogleDriveExport implements ExportDriver
{
    private const string FOLDER = 'Proxmotion server backups';

    private readonly GoogleDrive $drive;

    /** Read ahead: one request to Google for every megabyte would take hours for a large archive. */
    private string $ahead = '';

    private int $aheadFrom = 0;

    public function __construct(private readonly BackupExport $export)
    {
        $this->drive = GoogleDrive::with($export->target->config);
    }

    public function write(int $part, int $offset, $stream): void
    {
        $state = $this->export->checkpoint ?? [];

        if (! isset($state['upload'])) {
            // Saved before the first byte: cleaning up always knows the file.
            $this->export->forceFill(['remote_id' => $this->drive->newId()])->save();
            $state['upload'] = $this->drive->begin((string) $this->export->remote_id, $this->export->uuid.'.vma', $this->drive->folder(self::FOLDER), $this->export->size_bytes);
            $this->export->forceFill(['checkpoint' => $state])->save();
        }

        $this->drive->put($state['upload'], $offset, $this->export->size_bytes, $stream);
    }

    public function complete(): void
    {
        // The last part ended the upload.
        $this->open();
    }

    public function open(): Archive
    {
        $id = $this->export->remote_id ?? throw new RuntimeException;
        $size = $this->export->size_bytes;

        if ($this->drive->size($id) !== $size) {
            throw new RuntimeException;
        }

        return new Archive($size, function (int $offset, int $length) use ($id, $size): string {
            if ($offset < $this->aheadFrom || $offset + $length > $this->aheadFrom + strlen($this->ahead)) {
                $this->ahead = $this->drive->read($id, $offset, min(max($length, GoogleDrive::PIECE), $size - $offset));
                $this->aheadFrom = $offset;
            }

            return substr($this->ahead, $offset - $this->aheadFrom, $length);
        });
    }

    public function remove(): void
    {
        $upload = $this->export->checkpoint['upload'] ?? null;

        if (is_string($upload)) {
            $this->drive->abandon($upload);
        }

        if ($this->export->remote_id !== null) {
            $this->drive->delete($this->export->remote_id);
        }
    }
}
