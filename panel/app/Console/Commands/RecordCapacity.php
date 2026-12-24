<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Capacity\CapacityHistory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('capacity:record')]
#[Description('Record what nodes, storages and IPv4 pools hold today, for the capacity forecast (docs/adr/0094)')]
class RecordCapacity extends Command
{
    public function handle(CapacityHistory $history): int
    {
        $this->components->info("Recorded {$history->record()} capacity samples.");

        return self::SUCCESS;
    }
}
