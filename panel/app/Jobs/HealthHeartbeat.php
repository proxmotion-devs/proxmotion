<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Health\Heartbeats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class HealthHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Heartbeats::beat('worker');
    }
}
