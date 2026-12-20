<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Enums\NodeStatus;
use App\Models\Backup;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\Data\BackupVolume;
use App\Proxmox\Data\Upid;
use App\Proxmox\ProxmoxClientFactory;

/**
 * Deletes a backup from its storage (docs/adr/0051 §4), through the cluster
 * and node that have it, which may no longer be the server's. A backup
 * Proxmox no longer has counts as deleted, so running it again is safe.
 */
final readonly class DeleteBackupPipeline
{
    /** How long Proxmox may take to delete a backup file. */
    public const int TIMEOUT_SECONDS = 600;

    public function __construct(private ProxmoxClientFactory $clients) {}

    public function run(Task $task): void
    {
        $backup = Backup::query()
            ->where('server_id', $task->server_id)
            ->where('uuid', (string) ($task->input['backup'] ?? ''))
            ->first();

        if ($backup === null) {
            $task->completeStep('delete_backup', 'The backup was already deleted.');

            return;
        }

        $this->remove($backup);
        $task->completeStep('delete_backup');
    }

    /**
     * Delete the volume, then the row. Also used when a server is terminated.
     */
    public function remove(Backup $backup): void
    {
        $upid = $this->startRemoval($backup);

        if ($upid !== null) {
            $this->clients->forCluster($backup->cluster)->taskWaiter()->wait($upid, timeoutSeconds: self::TIMEOUT_SECONDS);
        }

        $backup->delete();
    }

    /**
     * Ask Proxmox to delete the volume, without waiting for it: the Proxmox
     * task to wait for, or null when there is none (Proxmox no longer has
     * the volume, or deleted it at once). The row stays; the caller deletes
     * it once the task has finished. Staged callers check the task between
     * runs (CreateBackupPipeline's retention).
     */
    public function startRemoval(Backup $backup): ?Upid
    {
        $node = $this->removalNode($backup);
        $client = $this->clients->forCluster($backup->cluster);
        $nodes = $client->nodes();
        $present = collect($nodes->backups($node, $backup->storage, $backup->vmid))
            ->contains(fn (BackupVolume $volume) => $volume->volume === $backup->volume);

        if ($present) {
            return $nodes->deleteVolume($node, $backup->storage, $backup->volume);
        }

        // After a VM leaves its pool, Proxmox hides its archives from a pool-limited
        // token. An empty list is only evidence of deletion with visibility of the VM's backups.
        $access = $client->access();
        if (! in_array('VM.Backup', $access->privilegesOn('/vms/'.$backup->vmid), true)
            || ! in_array('Datastore.Audit', $access->privilegesOn('/storage/'.$backup->storage), true)) {
            throw new ProvisioningException('The backup could not be confirmed absent. Check the Proxmox token privileges VM.Backup and Datastore.Audit.');
        }

        return null;
    }

    /**
     * The node to delete the backup through. A storage that is not shared is reached
     * only from the node it belongs to; a shared one from any online node of the
     * cluster that has it, so a backup node that is offline or gone does not stop it.
     */
    private function removalNode(Backup $backup): string
    {
        $own = $backup->node;

        if ($own !== null && $own->status === NodeStatus::Online) {
            return $own->name;
        }

        $shared = $backup->cluster->nodes()
            ->where('status', NodeStatus::Online)
            ->whereHas('storages', fn ($query) => $query->where('name', $backup->storage)->where('is_shared', true)->where('is_available', true))
            ->orderBy('name')
            ->value('name');

        if (is_string($shared)) {
            return $shared;
        }

        // Not shared (or no online node has it): only the backup's own node can reach it.
        return $own->name ?? throw new ProvisioningException('The node that has the storage of this backup is gone.');
    }
}
