<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Apps\AppInstallations;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Enums\NodeStatus;
use App\Enums\ServerStatus;
use App\Jobs\DeleteBackupVolume;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\IpAllocator;
use App\Provisioning\StaleVolumes;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\NodeInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Stops and deletes the VM with its disks and backups, then frees its IP addresses.
 * The server row is kept (status "terminated") for history and billing.
 */
final readonly class TerminateServerPipeline
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private IpAllocator $ips,
        private AppInstallations $apps,
        private StaleVolumes $staleVolumes,
        private DeleteBackupPipeline $backupDeleter,
    ) {}

    /**
     * Backups of terminated servers are deleted at once (docs/adr/0051 §4).
     * Proxmox lets a token reach a backup only through VM.Backup on its VM
     * (/vms/<vmid>), which a pool-limited token holds through the pool: once
     * the VM is deleted it is out of the pool, Proxmox lists none of its
     * backups to that token and refuses to delete them, so a deletion after
     * the VM left every archive on its storage (PVE 9.3.1, 2026-12-17). While
     * the VM is there they are deleted in this run, one after another; a
     * backup that cannot be deleted never stops the termination and keeps its
     * row. Without the VM (already gone) each is left to a job of its own
     * (DeleteBackupVolume), as before. With *Keep backups of terminated
     * servers* they stay until backups:prune deletes them (docs/adr/0051 §6).
     */
    private function deleteBackups(Task $task, Server $server, bool $vmPresent): void
    {
        $backups = $server->backups()->with(['cluster', 'node'])->get();

        if ($backups->isEmpty()) {
            return;
        }

        $days = (int) PanelSettings::get('backups_keep_terminated_days');

        if ($days > 0) {
            $task->completeStep('delete_backups', "Its backups are kept for {$days} days: ".$backups->count().'.');

            return;
        }

        if (! $vmPresent) {
            foreach ($backups as $backup) {
                DeleteBackupVolume::dispatch($backup->id);
            }

            $task->completeStep('delete_backups', 'Its backups are being deleted from their storage: '.$backups->count().'.');

            return;
        }

        $kept = $backups->reject(function (Backup $backup): bool {
            // Still being exported or downloaded: backups:prune deletes it once that is over.
            if ($backup->isPinned()) {
                return false;
            }

            try {
                $this->backupDeleter->remove($backup);

                return true;
            } catch (Throwable $e) {
                Log::warning('A backup of a terminated server could not be deleted from its storage.', [
                    'backup' => $backup->uuid,
                    'storage' => $backup->storage,
                    'volume' => $backup->volume,
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        });

        $task->completeStep('delete_backups', $kept->isEmpty()
            ? 'Its backups were deleted from their storage: '.$backups->count().'.'
            : 'Its backups were deleted from their storage: '.($backups->count() - $kept->count()).'. Kept, as they could not be deleted: '.$kept->count().'.');
    }

    public function run(Task $task): void
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $guest = $server->guest_type === GuestType::Lxc ? $client->lxc($server->node->name) : $client->qemu($server->node->name);
        $nodeLeft = false;
        $writtenOff = false;

        try {
            $config = $guest instanceof LxcResource ? CreateContainerPipeline::ownedConfig($guest, $server) : $guest->config($server->vmid);
        } catch (ProxmoxException $e) {
            // An administrator said the machine is gone for good (docs/adr/0057 §8), and it is
            // still out of reach: only the panel's side is cleaned up.
            $writtenOff = ($task->input['node_gone'] ?? false) === true && $server->onLostNode();

            if (! $writtenOff && ! $this->nodeLeft($client, $server)) {
                throw $e;
            }

            if ($writtenOff) {
                $this->assertNotElsewhere($client, $server);
            }

            $config = null;
            $nodeLeft = true;
        }

        // Another server's VM, one the panel never made (another MAC) or, before the server
        // was provisioned, one that is not its clone: never deleted in this server's name.
        if (! ($guest instanceof LxcResource)) {
            try {
                app(VmOwnership::class)->assertConfig($config, $server);
            } catch (ForeignVm) {
                throw ForeignVm::at($server->vmid);
            }
        }

        if ($config !== null) {
            // A shutdown, backup or other job may still hold the VM lock.
            $client->taskWaiter()->waitForVm($server->node->name, $server->vmid);

            // A lock no running task holds any more (e.g. a clone that was stopped) stays, and
            // Proxmox refuses to delete the VM; only root may lift it ("only root can set 'lock'
            // config", PVE 9.3.1, 2026-12-13), so the administrator has to, on the node.
            $lock = $guest->config($server->vmid)['lock'] ?? null;

            if (is_string($lock) && $lock !== '') {
                throw new ProvisioningException('The VM is locked (:lock) on Proxmox, so it cannot be deleted, and only root can unlock it. Run qm unlock :vmid on node :node (pct unlock for a container), then retry.', ['lock' => $lock, 'vmid' => (string) $server->vmid, 'node' => $server->node->name]);
            }

            if ($guest->status($server->vmid)['status'] === 'running') {
                $client->taskWaiter()->wait($guest->power($server->vmid, 'stop'), timeoutSeconds: 120);

                // For a VM Proxmox HA manages the stop only asks the HA manager, which stops it
                // a few seconds later (PVE 9.3.1, 2026-12-07); the VM is destroyed once it is off.
                for ($waited = 0; $waited < 120 && $guest->status($server->vmid)['status'] === 'running'; $waited += 2) {
                    Sleep::for(2)->seconds();
                }
            }

            $task->completeStep('stop');

            // While the VM is still in the pool, or Proxmox no longer lets the token reach them.
            $this->deleteBackups($task, $server, vmPresent: true);

            if ($guest instanceof LxcResource) {
                CreateContainerPipeline::ownedConfig($guest, $server);
            }
            $this->destroy($client, $guest, $server);
        } elseif (! $writtenOff && ! $client->cluster()->isVmidFree($server->vmid)) {
            throw new ProvisioningException($server->guest_type === GuestType::Lxc
                ? 'The LXC VMID is still in use. Check its location before releasing its addresses.'
                : 'The VMID is still in use on the cluster. Check its location before releasing its addresses.');
        }

        $this->apps->serverWiped($server, 'The server was terminated.');

        // Its snapshots went with the VM (docs/adr/0051 §3).
        $server->snapshots()->delete();
        // Old disk copies of a disk move are no part of the VM's config, so Proxmox leaves them.
        if ($writtenOff) {
            $server->forceFill(['stale_volumes' => null])->save();
        } else {
            $this->staleVolumes->clean($server, vmDeleted: true);
        }

        $task->completeStep('destroy', match (true) {
            $writtenOff => "The node {$server->node->name} was reported gone for good, so nothing was deleted there. If it ever runs again, delete the VM on it first: its addresses are free for other servers.",
            $nodeLeft => "The node {$server->node->name} has left the cluster, so nothing was deleted there. If it still runs, delete the VM on it.",
            default => null,
        });

        if ($config === null) {
            $this->deleteBackups($task, $server, vmPresent: false);
        }

        $this->ips->release($server);
        $task->completeStep('release_ips');

        $server->forceFill([
            'status' => ServerStatus::Terminated,
            'terminated_at' => now(),
            'root_password' => null,
        ])->save();

        // A terminated server's violations are over: left open they stayed on the dashboard
        // and were never pruned (resolved ones go after 90 days, docs/adr/0039).
        $server->usageViolations()->open()->update(['resolved_at' => now()]);
    }

    /**
     * A VM on shared storage may have been started on another node, by HA or by hand: it is
     * not gone with its node, and its addresses are still in use. A cluster that cannot be
     * asked at all has nothing to say here.
     */
    private function assertNotElsewhere(ProxmoxClient $client, Server $server): void
    {
        try {
            $guests = $client->cluster()->guests();
        } catch (ProxmoxException) {
            return;
        }

        foreach ($guests as $guest) {
            if ($guest->vmid === $server->vmid && $guest->node !== $server->node->name) {
                throw new ProvisioningException('The VM is on node :node now, so it is not gone. Accept its new node in the drift report, then delete the server.', ['node' => $guest->node]);
            }
        }
    }

    /**
     * Whether the server's node is no longer part of its cluster: Proxmox then fails every
     * request to it ("hostname lookup '<node>' failed", PVE 9.3.1, 2026-12-24), so its servers
     * could not be terminated, nor the node removed while they were on it (docs/adr/0057).
     * Both the last sync and Proxmox now have to say so; an offline node is still listed.
     */
    private function nodeLeft(ProxmoxClient $client, Server $server): bool
    {
        if ($server->node->status !== NodeStatus::Unknown) {
            return false;
        }

        $names = array_map(static fn (NodeInfo $node): string => $node->name, $client->nodes()->list());

        return $names !== [] && ! in_array($server->node->name, $names, true);
    }

    /**
     * Delete the VM. Proxmox looks for disks no config names on every storage of the node
     * (destroy-unreferenced-disks), and listing an RBD pool while other images of it are
     * deleted can fail ("rbd error: rbd: listing images failed: (2) No such file or
     * directory", 1 of 161 servers terminated at once, PVE 9.3.1, 2026-12-16), as can a
     * storage lock that timed out. While the VM is still there it is deleted again.
     */
    private function destroy(ProxmoxClient $client, QemuResource|LxcResource $guest, Server $server): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $client->taskWaiter()->wait($guest->destroy($server->vmid), timeoutSeconds: 600);

                return;
            } catch (ProxmoxTaskFailed $e) {
                $transient = preg_match("/rbd: listing images failed|can't lock file '[^']*\/pve-storage-[^']*' - got timeout/", $e->getMessage()) === 1;

                if (! $transient || $attempt >= 3 || $guest->config($server->vmid) === null) {
                    throw $e;
                }

                Sleep::for(10 * $attempt)->seconds();
            }
        }
    }
}
