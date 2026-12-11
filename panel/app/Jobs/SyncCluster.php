<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Infrastructure\ClusterSynchronizer;
use App\Models\Cluster;
use App\Proxmox\Exceptions\ProxmoxException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncCluster implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * How long the unique lock lives at most. Without it the lock never
     * expires, so a worker killed in the middle of a sync would keep every
     * later sync of the cluster from being queued until the key is deleted by
     * hand. Longer than a run and shorter than the 5 minutes between syncs.
     */
    public int $uniqueFor = 240;

    public function __construct(public Cluster $cluster) {}

    public function uniqueId(): string
    {
        return (string) $this->cluster->id;
    }

    public function handle(ClusterSynchronizer $synchronizer): void
    {
        try {
            $synchronizer->sync($this->cluster);
        } catch (ProxmoxException) {
            // Already recorded on the cluster (last_sync_error) and shown in the admin panel.
        }
    }
}
