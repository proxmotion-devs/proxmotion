<?php

declare(strict_types=1);

namespace App\Domain\Backups;

interface ExportDriver
{
    /** @param resource $stream */
    public function write(int $part, int $offset, $stream): void;

    public function complete(): void;

    public function open(): Archive;

    public function remove(): void;
}
