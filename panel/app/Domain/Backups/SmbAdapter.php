<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Support\Filesystem\FileStore;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;
use Throwable;

/** Panel backups in one folder of a Windows or Samba share (docs/adr/0084). */
final class SmbAdapter extends FileStore
{
    private const int PIECE = 8 * 1024 * 1024;

    public function __construct(private readonly SmbShare $share) {}

    public function fileExists(string $path): bool
    {
        try {
            return $this->share->size($path) !== null;
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        try {
            rewind($contents);
            $this->share->write($path, 0, $contents);

            if ($this->share->size($path) !== (int) (fstat($contents)['size'] ?? -1)) {
                throw new RuntimeException('The copy is not complete.');
            }
        } catch (Throwable $e) {
            rescue(fn () => $this->share->delete($path), report: false);

            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function readStream(string $path)
    {
        try {
            $size = $this->share->size($path);
            $stream = tmpfile();

            if ($size === null || $stream === false) {
                throw new RuntimeException('The file is not on the share.');
            }

            for ($offset = 0; $offset < $size; $offset += self::PIECE) {
                $length = min(self::PIECE, $size - $offset);
                $bytes = $this->share->read($path, $offset, $length);

                if (strlen($bytes) !== $length || fwrite($stream, $bytes) !== $length) {
                    throw new RuntimeException('A part of the file could not be read.');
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
            $this->share->delete($path);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            $size = $this->share->size($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage(), $e);
        }

        return $size === null ? throw UnableToRetrieveMetadata::fileSize($path) : new FileAttributes($path, $size);
    }
}
