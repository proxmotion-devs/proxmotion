<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Domain\Backups\ServerBackups;
use App\Domain\Servers\GuestScripts;
use App\Domain\Servers\ServerVerifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\AppInstallationStatus;
use App\Enums\ServerStatus;
use App\Models\AppInstallation;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Task;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\GuestRefresh;
use App\Provisioning\Stages\HasOwnDeadline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\Stages\WaitsForRemoteCompletion;
use App\Provisioning\StaleVolumes;
use App\Provisioning\VmLabels;
use App\Provisioning\VmOwnership;
use App\Provisioning\VmState;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use App\Proxmox\Resources\QemuResource;
use RuntimeException;

/**
 * Replaces a server's VM with a backup of it (docs/adr/0051 §4): stop →
 * restore over the VM (same VMID, the backup's MAC address, the disks on
 * the server's storage) → the panel's state written back (§5): resources,
 * port speed, disk size, firewall, notes and tags → started again when it
 * ran → its addresses, hostname and SSH keys written into the guest →
 * checked from inside.
 * Cloud-init settings stay as the backup has them. The restore deletes the
 * VM's snapshots. Staged (docs/adr/0032) with the backup deadline.
 */
final readonly class RestoreBackupPipeline implements HasOwnDeadline, StagedPipeline, WaitsForRemoteCompletion
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private StageRunner $stages,
        private VmState $vm,
        private GuestScripts $guestScripts,
        private GuestRefresh $refresh,
        private ServerVerifier $verifier,
        private VmOwnership $ownership,
    ) {}

    public function stages(): array
    {
        return ['stop', 'restore', 'configure', 'resize', 'firewall', 'start', 'wait_agent', 'refresh', 'verify'];
    }

    public function deadlineMinutes(): int
    {
        return (int) PanelSettings::get('backup_deadline_minutes');
    }

    public function waitsForRemoteCompletion(Task $task): bool
    {
        return $task->stage === 'restore' && is_string($task->stageValue('upid'));
    }

    public function runStage(Task $task, string $stage): ?int
    {
        $server = $task->server;

        return match ($stage) {
            'stop' => $this->stop($task, $server),
            'restore' => $this->restore($task, $server, $this->backup($task)),
            'configure' => $this->configure($task, $server),
            'resize' => $this->resize($task, $server),
            'firewall' => $this->firewall($task, $server),
            'start' => $this->start($task, $server),
            'wait_agent' => $this->wasRunning($task) ? $this->waitForAgent($task, $server) : null,
            'refresh' => $this->wasRunning($task) ? $this->refreshGuest($task, $server) : null,
            // Checked from inside like a new server (docs/adr/0051 §5); never fails the restore.
            'verify' => $this->finish($task, $server),
            default => throw new RuntimeException("Unknown stage {$stage}."),
        };
    }

    /**
     * Remember whether it ran, then stop it: its disks are replaced next,
     * so a clean shutdown gains nothing. A VM an earlier failed restore left
     * without a configuration is restored from scratch (vm_missing). A task
     * that still holds the VM (a shutdown, a backup) is waited for between
     * runs.
     */
    private function stop(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        if (($task->input['vm_missing'] ?? false) === true) {
            return null;
        }

        // Nothing is stopped for a backup that is gone or that its node cannot reach any more.
        $backup = $this->backup($task);

        if ($task->stageValue('stop_sent') !== true && ($refusal = ServerBackups::notRestorable($backup, $server)) !== null) {
            throw $refusal;
        }

        if ($task->stageValue('stop_sent') !== true && $qemu->config($server->vmid) === null) {
            // Restored from scratch only under a VMID no VM or container of the cluster has.
            if (! $client->cluster()->isVmidFree($server->vmid)) {
                throw ForeignVm::refused($server->vmid);
            }

            $task->rememberInput('vm_missing', true);
            if (! is_bool($task->input['was_running'] ?? null)) {
                $task->rememberInput('was_running', false);
            }
            $task->completeStep('stop', 'The VM has no configuration (an earlier restore failed): it is restored from scratch.');

            return null;
        }

        if (! is_bool($task->input['was_running'] ?? null)) {
            if ($client->tasks()->activeForVm($server->node->name, $server->vmid) !== []) {
                return 5;
            }

            $status = $qemu->status($server->vmid);
            // A paused (suspended, docs/adr/0058) server stays off afterwards.
            $task->rememberInput('was_running', $status['status'] === 'running' && ! $status['paused']);
        }

        if ($task->stageValue('stop_sent') !== true) {
            $delay = $this->stages->proxmoxTask(
                $task,
                $client,
                fn () => $qemu->status($server->vmid)['status'] === 'running' ? $qemu->power($server->vmid, 'stop') : null,
                timeoutSeconds: 120,
            );

            if ($delay !== null) {
                return $delay;
            }

            $task->rememberForStage(['stop_sent' => true]);
        }

        // Proxmox HA stops a VM it manages a few seconds after the task.
        $delay = $this->stages->until($task, fn () => $qemu->status($server->vmid)['status'] !== 'running', 120, 'The server was still running :seconds seconds after it was stopped.');

        if ($delay === null) {
            $task->completeStep('stop');
        }

        return $delay;
    }

    private function restore(Task $task, Server $server, Backup $backup): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $mismatchAllowed = ($task->input['allow_identity_mismatch'] ?? false) === true;

        try {
            $delay = $this->stages->proxmoxTask(
                $task,
                $client,
                // A VM restored from scratch joins the resource pool again (its pool privileges no longer reach it otherwise).
                function () use ($client, $qemu, $server, $task, $backup, $mismatchAllowed) {
                    $this->assertRestorable($client, $qemu, $server, $task, $mismatchAllowed);

                    return $qemu->restore(
                        $server->vmid,
                        $backup->volume,
                        $server->storage?->name,
                        ($task->input['vm_missing'] ?? false) === true ? $server->cluster->resource_pool : null,
                        allowIdentityMismatch: $mismatchAllowed,
                    );
                },
                timeoutSeconds: null,
                pollSeconds: 15,
            );
        } catch (ProxmoxTaskFailed $e) {
            // A reinstall clones a new VM, and Proxmox 9 refuses a backup of
            // the VM it replaced ("backup belongs to another guest … use
            // 'allow-identity-mismatch'", PVE 9.3.1, 2026-12-09). The backup is
            // this server's, so the restore runs again with that flag, sent only
            // then because older versions do not know it.
            if ($mismatchAllowed || ! str_contains($e->getMessage(), 'allow-identity-mismatch')) {
                throw $e;
            }

            $task->rememberInput('allow_identity_mismatch', true);
            $task->rememberForStage(['upid' => null, 'upid_deadline' => null]);

            return 1;
        }

        if ($delay !== null) {
            return $delay;
        }

        // Give the remaining stages time to reconcile the guest after a late restore.
        if ($task->deadline_at?->isPast()) {
            $task->forceFill(['deadline_at' => now()->addMinutes($this->deadlineMinutes())])->save();
        }

        // The restore replaced the VM's disks, and its snapshots with them.
        $server->snapshots()->delete();
        // Old copies a disk move left were deleted with the VM's disks, and the restored VM may reuse their names.
        StaleVolumes::drop($server);
        // Apps installed since the backup are gone from the disk.
        AppInstallation::query()
            ->where('server_id', $server->id)
            ->where('created_at', '>', $backup->created_at)
            ->where('status', '!=', AppInstallationStatus::Removed)
            ->update(['status' => AppInstallationStatus::Removed, 'updated_at' => now()]);
        // The guest's system and root password are those of the backup's time; its
        // addresses, hostname and SSH keys go in at the (next) start (GuestRefresh).
        $server->forceFill([
            'os_template_id' => $backup->os_template_id ?? $server->os_template_id,
            'root_password' => null,
            'root_password_unrevealed' => false,
            'reboot_required' => false,
            'guest_refresh_pending' => true,
            // The last checks from inside describe the disk before the restore.
            'verification' => null,
        ])->save();
        $task->completeStep('restore');

        return null;
    }

    /**
     * Right before Proxmox overwrites the VM: still the server's own VM, or
     * (restored from scratch) still no VM under its VMID. Before an identity
     * mismatch is overridden the VM must be the server's by its notes or MAC
     * address.
     *
     * @throws ForeignVm
     */
    private function assertRestorable(ProxmoxClient $client, QemuResource $qemu, Server $server, Task $task, bool $mismatchAllowed): void
    {
        $config = $qemu->config($server->vmid);

        if ($config === null) {
            if (! $client->cluster()->isVmidFree($server->vmid)) {
                throw ForeignVm::refused($server->vmid);
            }

            return;
        }

        $this->ownership->assertConfig($config, $server, strict: $mismatchAllowed || $task->dispatch === 0);
    }

    /**
     * The panel's state back over the backup's (docs/adr/0051 §5).
     */
    private function configure(Task $task, Server $server): null
    {
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);

        $this->vm->configure($server, $qemu);
        $task->completeStep('configure', VmLabels::apply($qemu, $server));

        return null;
    }

    /**
     * Grow the restored disk to the server's size, checked between runs.
     * "grown" is only ever set, so a stage run again still runs the
     * disk_resized script afterwards.
     */
    private function resize(Task $task, Server $server): ?int
    {
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $delay = $this->stages->proxmoxTask($task, $client, function () use ($task, $server, $qemu): ?Upid {
            $disk = BootDisk::fromConfig($qemu->config($server->vmid) ?? []) ?? throw new RuntimeException('Could not find the boot disk of the VM.');

            if ($disk->sizeMib >= $server->disk_mib) {
                return null;
            }

            $task->rememberInput('grown', true);
            $server->forceFill(['disk_resize_pending' => true])->save();

            return $qemu->resize($server->vmid, $disk->key, $server->disk_mib);
        }, timeoutSeconds: 600);

        if ($delay === null) {
            $task->completeStep('resize');
        }

        return $delay;
    }

    private function firewall(Task $task, Server $server): null
    {
        $this->vm->firewall($server, $this->clients->forCluster($server->cluster)->qemu($server->node->name));
        $task->completeStep('firewall');

        return null;
    }

    private function start(Task $task, Server $server): ?int
    {
        if (! $this->wasRunning($task)) {
            $task->completeStep('start', 'The server was not running before the restore and stays stopped. Its addresses, hostname and SSH keys are written into it when it is started through the panel.');

            return null;
        }

        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);

        $delay = $this->stages->proxmoxTask(
            $task,
            $client,
            fn () => $qemu->status($server->vmid)['status'] !== 'running' ? $qemu->power($server->vmid, 'start') : null,
            timeoutSeconds: 300,
        );

        if ($delay === null) {
            $task->completeStep('start');
        }

        return $delay;
    }

    private function waitForAgent(Task $task, Server $server): ?int
    {
        $state = $task->stage_state ?? [];
        $delay = $this->guestScripts->checkReady($task, $server, $state);
        $task->rememberForStage($state);

        return $delay;
    }

    /**
     * Addresses, hostname and SSH keys into the guest; when its agent did
     * not answer, they follow at the next start through the panel.
     */
    private function refreshGuest(Task $task, Server $server): null
    {
        // The disk script too, when the restore grew the disk (servers.disk_resize_pending).
        $this->refresh->run($task, $server->refresh(), waitForAgent: false);

        return null;
    }

    /**
     * Checked from inside when it runs; a restore run again (Retry) after a
     * failed one brings the server back.
     */
    private function finish(Task $task, Server $server): null
    {
        if ($this->wasRunning($task)) {
            $this->verify($task, $server);
        }

        if ($server->refresh()->status === ServerStatus::Error) {
            $server->forceFill(['status' => ServerStatus::Active])->save();
        }

        return null;
    }

    private function verify(Task $task, Server $server): null
    {
        $this->verifier->verifyStep($task, $server->refresh());

        return null;
    }

    private function wasRunning(Task $task): bool
    {
        return ($task->input['was_running'] ?? false) === true;
    }

    private function backup(Task $task): Backup
    {
        return Backup::query()
            ->where('server_id', $task->server_id)
            ->where('uuid', (string) ($task->input['backup'] ?? ''))
            ->first() ?? throw new RuntimeException('The backup no longer exists.');
    }
}
