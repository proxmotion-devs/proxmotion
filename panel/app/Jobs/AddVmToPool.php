<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\User;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Puts a VM outside the cluster's resource pool into it, so it can be
 * adopted. Proxmox asks for Pool.Allocate on the pool and VM.Allocate on the
 * VM itself, which a token limited to the pool does not have: then the
 * refusal is shown on the adopt page and the VM stays where it is.
 */
class AddVmToPool implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** How long the adopt page shows that a move is under way or failed. */
    public const int SHOWN_SECONDS = 900;

    public function __construct(public int $clusterId, public int $vmid, public ?int $userId = null, public ?string $ipAddress = null) {}

    public static function stateKey(Cluster $cluster, int $vmid): string
    {
        return "adopt:pool:{$cluster->id}:{$vmid}";
    }

    public function handle(ProxmoxClientFactory $clients): void
    {
        $cluster = Cluster::query()->find($this->clusterId);

        if ($cluster === null || $cluster->resource_pool === null) {
            return;
        }

        $key = self::stateKey($cluster, $this->vmid);
        $actor = $this->userId === null ? null : User::query()->find($this->userId);

        try {
            $clients->forCluster($cluster)->pools()->addVm($cluster->resource_pool, $this->vmid);
        } catch (ProxmoxException $e) {
            Cache::put($key, ['state' => 'failed', 'error' => Str::limit($e->getMessage(), 490)], self::SHOWN_SECONDS);
            AuditLog::record('vm.add_to_pool_failed', $actor, $cluster, ['vmid' => $this->vmid, 'pool' => $cluster->resource_pool, 'error' => Str::limit($e->getMessage(), 490)], $this->ipAddress);

            return;
        }

        Cache::forget($key);
        AuditLog::record('vm.added_to_pool', $actor, $cluster, ['vmid' => $this->vmid, 'pool' => $cluster->resource_pool], $this->ipAddress);
    }
}
