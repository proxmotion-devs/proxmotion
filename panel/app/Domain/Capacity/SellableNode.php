<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

use App\Models\Node;

/** How many more servers of one package a node takes on its own, and what stops the next one. */
final readonly class SellableNode
{
    /**
     * @param  array{cpu: int|null, memory: int|null, slots: int|null, disk: int, addresses: int|null}  $fits  servers each resource alone allows; null: no limit
     */
    public function __construct(
        public Node $node,
        public int $count,
        public SellableLimit $limit,
        public array $fits,
    ) {}
}
