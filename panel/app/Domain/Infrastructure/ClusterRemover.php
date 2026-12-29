<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Backups\BackupJobCollector;
use App\Domain\Errors\OperationErrors;
use App\Domain\Notes\InternalNotes;
use App\Enums\ServerStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\Notice;
use App\Models\ProxmoxTemplate;
use App\Models\ServerDrift;
use App\Models\ServerMove;
use App\Models\TemplateCopy;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Removes a cluster or standalone node from the panel, also one that can no
 * longer be reached (docs/adr/0057 §7). Nothing is changed on Proxmox. It is
 * soft-deleted with its nodes, without its API tokens: deleted servers and
 * past moves keep pointing at it. Adding it again makes a new cluster.
 */
final readonly class ClusterRemover
{
    public function __construct(private NodeRemover $nodes, private OperationErrors $errors) {}

    /**
     * @param  array<string, mixed>  $details  what the activity log keeps of its connection
     *
     * @throws NodeNotRemovable
     */
    public function remove(Cluster $cluster, User $admin, array $details, ?string $ipAddress = null): void
    {
        try {
            Cache::lock('cluster-sync:'.$cluster->id, 60)->block(15, function () use ($cluster, $admin, $details, $ipAddress): void {
                Cache::lock("provisioning:location:{$cluster->location_id}", 30)->block(15, function () use ($cluster, $admin, $details, $ipAddress): void {
                    DB::transaction(fn () => $this->removeLocked($cluster, $admin, $details, $ipAddress));
                });
            });
        } catch (LockTimeoutException) {
            throw new NodeNotRemovable('This cluster is currently busy. Try again in a moment.');
        }

        $this->errors->clusterSynced($cluster);
        // No recovery is announced: the trouble went with the cluster.
        Notice::query()->where('dedup_key', "cluster:{$cluster->id}")->whereNull('resolved_at')->update(['resolved_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function removeLocked(Cluster $cluster, User $admin, array $details, ?string $ipAddress): void
    {
        $locked = Cluster::query()->whereKey($cluster->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new NodeNotRemovable('This cluster has already been removed.');
        }

        $servers = $locked->servers()->where('status', '!=', ServerStatus::Terminated)->count();

        if ($servers > 0) {
            throw new NodeNotRemovable(':count servers are still in this cluster. Move or delete them first; if it is gone for good, tick that on the delete dialog of each server.', ['count' => (string) $servers]);
        }

        $moves = ServerMove::query()->unfinished()
            ->where(fn ($query) => $query->where('source_cluster_id', $locked->id)->orWhere('target_cluster_id', $locked->id));

        if ($moves->exists()) {
            throw new NodeNotRemovable('A move from or to this cluster is not finished yet.');
        }

        if (TemplateCopy::query()->busy()->where('cluster_id', $locked->id)->exists()) {
            throw new NodeNotRemovable('A template copy in this cluster is not finished yet.');
        }

        // Its archives stay on Proxmox; without the cluster nothing could restore or delete them here.
        $backups = Backup::query()->where('cluster_id', $locked->id)->delete();

        AuditLog::record('cluster.deleted', $admin, $locked, [...$details, 'nodes' => $locked->nodes()->orderBy('name')->pluck('name')->all(), 'backups_forgotten' => $backups], $ipAddress);

        foreach ($locked->nodes()->get() as $node) {
            $this->nodes->discard($node);
        }

        ProxmoxTemplate::query()->where('cluster_id', $locked->id)->delete();
        ServerDrift::query()->where('cluster_id', $locked->id)->delete();
        foreach (BackupJob::query()->where('cluster_id', $locked->id)->get() as $job) {
            Notice::query()->where('dedup_key', BackupJobCollector::key($job))->whereNull('resolved_at')->update(['resolved_at' => now()]);
            $job->delete();
        }
        InternalNotes::forget($locked);

        // Only its history is kept, never a way in.
        $locked->forceFill([
            'is_active' => false,
            'token_secret' => '',
            'incoming_token_id' => null,
            'incoming_token_secret' => null,
            'last_sync_error' => null,
        ])->save();
        $locked->delete();
    }
}
