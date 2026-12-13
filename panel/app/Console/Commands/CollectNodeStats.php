<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Dashboard\LiveMetrics;
use App\Models\Cluster;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('nodes:stats {--force : Read even inside the interval of Panel settings}')]
#[Description("Read the nodes' live figures and recent Proxmox tasks for the dashboard (docs/adr/0059)")]
class CollectNodeStats extends Command
{
    public function handle(LiveMetrics $metrics): int
    {
        if (! $this->option('force') && ! LiveMetrics::isDue()) {
            return self::SUCCESS;
        }

        $errors = $metrics->collectAll();

        foreach ($errors as $clusterId => $error) {
            $name = Cluster::query()->whereKey($clusterId)->value('name');
            $this->components->error("{$name}: {$error}");
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
