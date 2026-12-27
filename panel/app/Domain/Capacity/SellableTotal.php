<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

/** How many more servers of one package a set of nodes takes together, what they share counted once. */
final readonly class SellableTotal
{
    /**
     * @param  array<int, int>  $perNode  servers by node id, one way to fill them
     */
    public function __construct(
        public int $count,
        public SellableLimit $limit,
        public array $perNode,
    ) {}
}
