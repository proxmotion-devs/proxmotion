<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use Closure;
use Generator;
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

    /** @return Generator<int, string> */
    public function chunks(): Generator
    {
        for ($offset = 0; $offset < $this->size; $offset += 1048576) {
            yield $this->read($offset, min(1048576, $this->size - $offset));
        }
    }
}
