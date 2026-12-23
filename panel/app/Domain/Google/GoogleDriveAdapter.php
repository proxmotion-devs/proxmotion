<?php

declare(strict_types=1);

namespace App\Domain\Google;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use Throwable;

/**
 * Panel backups in one folder of a Google Drive (docs/adr/0083): write, read
 * and delete files by name. Nothing else is needed, so nothing else works.
 */
final class GoogleDriveAdapter implements FilesystemAdapter
{
    /** @var array<string, string> IDs of the files written here: a search may not list them yet */
    private array $written = [];

    public function __construct(private readonly GoogleDrive $drive, private readonly string $folder) {}

    private function id(string $path): ?string
    {
        return $this->written[$path] ?? $this->drive->named($path)[0] ?? null;
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->id($path) !== null;
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        return $path === '';
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false || fwrite($stream, $contents) !== strlen($contents)) {
            throw UnableToWriteFile::atLocation($path);
        }

        try {
            $this->writeStream($path, $stream, $config);
        } finally {
            fclose($stream);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $address = null;

        try {
            $size = (int) (fstat($contents)['size'] ?? 0);
            $id = $this->drive->newId();
            $address = $this->drive->begin($id, $path, $this->drive->folder($this->folder), $size);
            rewind($contents);

            for ($offset = 0; $offset < $size; $offset += GoogleDrive::PIECE) {
                $piece = fopen('php://temp/maxmemory:'.(GoogleDrive::PIECE + 1), 'w+b');

                if ($piece === false) {
                    throw new DriveFailed('A part of the file could not be read.');
                }

                try {
                    if (stream_copy_to_stream($contents, $piece, GoogleDrive::PIECE) !== min(GoogleDrive::PIECE, $size - $offset)) {
                        throw new DriveFailed('A part of the file could not be read.');
                    }

                    $this->drive->put($address, $offset, $size, $piece);
                } finally {
                    fclose($piece);
                }
            }

            if ($this->drive->size($id) !== $size) {
                throw new DriveFailed('The copy in Google Drive is not complete.');
            }

            $this->written[$path] = $id;
        } catch (Throwable $e) {
            if ($address !== null) {
                rescue(fn () => $this->drive->abandon($address), report: false);
            }

            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function read(string $path): string
    {
        return (string) stream_get_contents($this->readStream($path));
    }

    public function readStream(string $path)
    {
        try {
            $id = $this->id($path);
            $size = $id === null ? null : $this->drive->size($id);
            $stream = tmpfile();

            if ($id === null || $size === null || $stream === false) {
                throw new DriveFailed('The file is not in Google Drive.');
            }

            for ($offset = 0; $offset < $size; $offset += GoogleDrive::PIECE) {
                $length = min(GoogleDrive::PIECE, $size - $offset);
                $bytes = $this->drive->read($id, $offset, $length);

                if (strlen($bytes) !== $length || fwrite($stream, $bytes) !== $length) {
                    throw new DriveFailed('A part of the file could not be read.');
                }
            }

            rewind($stream);

            return $stream;
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function delete(string $path): void
    {
        try {
            $ids = $this->drive->named($path);

            if (isset($this->written[$path])) {
                $ids[] = $this->written[$path];
            }

            foreach (array_unique($ids) as $id) {
                $this->drive->delete($id);
            }

            unset($this->written[$path]);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            $id = $this->id($path);
            $size = $id === null ? null : $this->drive->size($id);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage(), $e);
        }

        return $size === null ? throw UnableToRetrieveMetadata::fileSize($path) : new FileAttributes($path, $size);
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, 'Not supported.');
    }

    public function createDirectory(string $path, Config $config): void
    {
        throw UnableToCreateDirectory::atLocation($path, 'Not supported.');
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Not supported.');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::lastModified($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return [];
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::fromLocationTo($source, $destination);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::fromLocationTo($source, $destination);
    }
}
