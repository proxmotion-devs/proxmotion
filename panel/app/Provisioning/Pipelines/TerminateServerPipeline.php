<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Apps\AppInstallations;
use App\Domain\Settings\PanelSettings;
use App\Enums\GuestType;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Jobs\DeleteBackupVolume;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\IpAllocator;
use App\Provisioning\StaleVolumes;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\LxcResource;
use Illuminate\Support\Sleep;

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
    ) {}

    /**
     * Backups of terminated servers are deleted at once (docs/adr/0051 §4),
     * each by a job of its own: deleting one can take minutes, and the
     * termination must not wait for all of them in one run. A backup that
     * cannot be deleted never stops the termination (DeleteBackupVolume).
     * With *Keep backups of terminated servers* they stay until
     * backups:prune deletes them (docs/adr/0051 §6).
     */
    private function deleteBackups(Task $task, Server $server): void
    {
        $backups = $server->backups()->pluck('id');

        if ($backups->isEmpty()) {
            return;
        }

        $days = (int) PanelSettings::get('backups_keep_terminated_days');

        if ($days > 0) {
            $task->completeStep('delete_backups', "Its backups are kept for {$days} days: ".$backups->count().'.');

            return;
        }

        foreach ($backups as $id) {
            DeleteBackupVolume::dispatch($id);
        }

        $task->completeStep('delete_backups', 'Its backups are being deleted from their storage: '.$backups->count().'.');
    }

    public function run(Task $task): void
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $guest = $server->guest_type === GuestType::Lxc ? $client->lxc($server->node->name) : $client->qemu($server->node->name);
        $config = $guest instanceof LxcResource ? CreateContainerPipeline::ownedConfig($guest, $server) : $guest->config($server->vmid);

        if (! ($guest instanceof LxcResource) && CreateServerPipeline::belongsToAnotherServer($config, $server)) {
            throw ForeignVm::at($server->vmid);
        }

        if ($config !== null
            && ! ($guest instanceof LxcResource)
            && $server->provisioned_at === null
            && $server->origin === ServerOrigin::Provisioned
            && ! CreateServerPipeline::isOwnedConfig($config, $server)) {
            throw ForeignVm::at($server->vmid);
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

            if ($guest instanceof LxcResource) {
                CreateContainerPipeline::ownedConfig($guest, $server);
            }
            $client->taskWaiter()->wait($guest->destroy($server->vmid), timeoutSeconds: 600);
        } elseif (! $client->cluster()->isVmidFree($server->vmid)) {
            throw new ProvisioningException($server->guest_type === GuestType::Lxc
                ? 'The LXC VMID is still in use. Check its location before releasing its addresses.'
                : 'The VMID is still in use on the cluster. Check its location before releasing its addresses.');
        }

        $this->apps->serverWiped($server, 'The server was terminated.');

        // Its snapshots went with the VM (docs/adr/0051 §3).
        $server->snapshots()->delete();
        // Old disk copies of a disk move are no part of the VM's config, so Proxmox leaves them.
        $this->staleVolumes->clean($server, vmDeleted: true);
        $task->completeStep('destroy');

        $this->deleteBackups($task, $server);

        $this->ips->release($server);
        $task->completeStep('release_ips');

        $server->forceFill([
            'status' => ServerStatus::Terminated,
            'terminated_at' => now(),
            'root_password' => null,
        ])->save();
    }
}
