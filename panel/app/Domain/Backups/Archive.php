<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use Closure;
use RuntimeException;

/** A seekable archive. A short read never counts as a successful transfer. */
final readonly class Archive
{
    /** @param Closure(int,int):mixed $read */
    public function __construct(public int $size, private Closure $read) {}

    public function read(int $offset, int $length): string
    {
        $data = ($this->read)($offset, $length);
        if (! is_string($data) || strlen($data) !== $length) {
            throw new RuntimeException;
        }

        return $data;
    }
}
