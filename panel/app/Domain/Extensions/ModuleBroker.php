<?php

declare(strict_types=1);

namespace App\Domain\Extensions;

interface ModuleBroker
{
    /** @param array<mixed> $call */
    public function answer(array $call): mixed;
}
