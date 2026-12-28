<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Enums\GuestType;
use App\Enums\ServerMoveStatus;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Pipelines\MoveDiskPipeline;
use App\Provisioning\StaleVolumes;
use App\Provisioning\TaskRunner;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Moving a server's disks to another storage of its node, e.g. from a
 * full disk to an emptier one, or from a slow one to an SSD. Proxmox copies
 * them (`move_disk`, live while the VM runs) and deletes the old volume once
 * the copy is in use; the VM keeps its node, VMID, addresses and
 * configuration. A move_disk task (MoveDiskPipeline).
 */
final readonly class DiskMover
{
    public function __construct(
        private TaskRunner $tasks,
        private ProxmoxClientFactory $clients,
    ) {}

    /**
     * The storages of the server's node its disk can go to: available,
     * taking VM disks, including its current one only to finish an incomplete move.
     *
     * @return Collection<int, Storage>
     */
    public static function targets(Server $server): Collection
    {
        return Storage::query()
            ->where('node_id', $server->node_id)
            ->where('is_available', true)
            ->when($server->storage_id !== null && ! self::canResume($server), fn ($query) => $query->whereKeyNot($server->storage_id))
            ->orderBy('name')
            ->get()
            ->filter(fn (Storage $storage) => $storage->supportsVmDisks())
            ->values();
    }

    public static function canResume(Server $server): bool
    {
        $latest = $server->tasks()->where('type', TaskType::MoveDisk)->latest('id')->first(['status', 'input', 'steps']);

        if ($latest === null || ($latest->input['storage_id'] ?? null) !== $server->storage_id) {
            return false;
        }

        if ($latest->status === TaskStatus::Failed) {
            return true;
        }

        // Older releases could report success even though an attached disk was left behind.
        return $latest->status === TaskStatus::Succeeded && collect($latest->steps)->contains(
            fn (array $step): bool => $step['key'] === 'move_disk'
                && str_starts_with($step['message'] ?? '', 'Some small disks (EFI disk, TPM state or cloud-init drive) stayed where they were'),
        );
    }

    /**
     * Why the disk cannot be moved now, or null.
     */
    public static function unavailable(Server $server): ?ProvisioningException
    {
        if ($server->guest_type === GuestType::Lxc) {
            return new ProvisioningException('Only the disks of KVM servers can be moved.');
        }

        if ($server->status !== ServerStatus::Active) {
            return new ProvisioningException('Only the disk of an active server can be moved.');
        }

        // Proxmox keeps the old volume while snapshots refer to it, so the room would not be freed.
        if ($server->snapshots()->exists()) {
            return new ProvisioningException('Delete the server\'s snapshots before moving its disk: Proxmox keeps the old disk while snapshots use it.');
        }

        return null;
    }

    /**
     * MiB of disks that queued or running disk moves and resource changes are
     * still bringing to $storage: its free room does not show them yet.
     */
    public static function queuedTo(Storage $storage): int
    {
        $storageIds = $storage->is_shared
            ? Storage::query()->where('name', $storage->name)->where('is_shared', true)
                ->whereIn('node_id', Node::query()->where('cluster_id', $storage->node->cluster_id)->select('id'))
                ->pluck('id')
                ->all()
            : [$storage->id];

        $queued = (int) Server::query()
            ->whereIn('status', [ServerStatus::Pending, ServerStatus::Provisioning])
            ->whereIn('storage_id', $storageIds)
            ->sum('disk_mib');

        $queued += (int) ServerMove::query()
            ->whereNull('server_moves.recorded_at')
            ->where(fn ($query) => $query
                ->whereIn('server_moves.status', [ServerMoveStatus::Queued, ServerMoveStatus::Running])
                ->orWhereNotNull('server_moves.settling_at')
                ->orWhereNotNull('server_moves.migrated_at'))
            ->whereIn('server_moves.target_storage_id', $storageIds)
            ->join('servers', 'servers.id', '=', 'server_moves.server_id')
            ->where('servers.status', '!=', ServerStatus::Terminated)
            ->where(fn ($query) => $query->whereNull('servers.storage_id')->orWhereNotIn('servers.storage_id', $storageIds))
            ->sum('servers.disk_mib');

        foreach (Task::query()
            ->where('type', TaskType::MoveDisk)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->whereIn('input->storage_id', $storageIds)
            ->with('server:id,storage_id,disk_mib')
            ->get(['id', 'server_id', 'input']) as $task) {
            $server = $task->server;
            $required = is_numeric($task->input['required_mib'] ?? null) ? (int) $task->input['required_mib'] : $server->disk_mib;

            // Once the boot disk moved, the storage's free space may reflect it only partially,
            // so reserve the remaining additional disks without double-counting the boot disk.
            if (! ($task->input['resume'] ?? false) && $server->storage_id !== null && in_array($server->storage_id, $storageIds, true)) {
                $queued += max(0, $required - $server->disk_mib);
            } else {
                $queued += $required;
            }
        }

        foreach (Task::query()
            ->where('type', TaskType::ChangeResources)
            ->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])
            ->with('server:id,storage_id,disk_mib')
            ->get(['id', 'server_id', 'input']) as $task) {
            $server = $task->server;
            $target = (int) ($task->input['target_disk_mib'] ?? 0);

            if ($server->storage_id !== null && in_array($server->storage_id, $storageIds, true) && $target > $server->disk_mib) {
                $queued += $target - $server->disk_mib;
            }
        }

        return $queued;
    }

    /**
     * Queue the move of the server's disks to $storage.
     *
     * @throws ProvisioningException
     */
    public function move(Server $server, Storage $storage, User $actor, ?string $ipAddress = null): Task
    {
        if (($refusal = self::unavailable($server)) !== null) {
            throw $refusal;
        }

        if (! self::targets($server)->contains(fn (Storage $target) => $target->is($storage))) {
            throw new ProvisioningException('The disk cannot be moved to this storage: choose an available storage of the server\'s node that takes VM disks.');
        }

        // Proxmox names a cloud-init drive alike on every storage, so a copy the running VM still
        // holds there (deleted at its next start or restart) would stop the move only after its
        // boot disk was copied (PVE 9.3.1, 2026-12-17).
        foreach (StaleVolumes::entries($server) as $entry) {
            if ($entry['cluster_id'] === $server->cluster_id && $entry['node'] === $server->node->name && $entry['vmid'] === $server->vmid
                && str_starts_with($entry['volume'], $storage->name.':') && MoveDiskPipeline::isCloudInit($entry['volume'])) {
                throw new ProvisioningException('An old copy of the server\'s cloud-init drive on :storage stays in use until the server restarts. Restart it through the panel, then move its disks.', ['storage' => $storage->name]);
            }
        }

        try {
            $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
            $config = $qemu->config($server->vmid);
            $tpm = MoveDiskPipeline::volumes($config ?? [])['tpmstate0'] ?? null;
            $tpmInUse = $tpm !== null && ! str_starts_with($tpm, $storage->name.':') && $qemu->status($server->vmid)['status'] === 'running';
        } catch (ProxmoxException) {
            throw new ProvisioningException('Could not read the VM configuration from Proxmox to check disk sizes.');
        }

        if ($config === null) {
            throw new ProvisioningException('Could not find the VM on Proxmox.');
        }

        // Proxmox moves a TPM state only while the VM is off, so the move would stop
        // after the boot disk was copied (PVE 9.3.1, 2026-12-22).
        if ($tpmInUse) {
            throw new ProvisioningException('The server has a TPM, which Proxmox moves only while the server is off. Shut it down, then move its disks.');
        }

        $requiredMib = MoveDiskPipeline::requiredMib($config, $storage->name, $server->disk_mib);

        // Under the location's lock, so two moves to one storage never both count its free room.
        $task = Cache::lock("provisioning:location:{$server->location_id}", 30)->block(15, function () use ($server, $storage, $actor, $requiredMib) {
            $storage->refresh();
            $free = $storage->freeBytes();
            $needed = ($requiredMib + self::queuedTo($storage)) * 1024 * 1024;

            if ($free !== null && $free < $needed) {
                throw new ProvisioningException('The storage :storage has too little free room for the server\'s disk.', ['storage' => $storage->name]);
            }

            return $this->tasks->start($server, TaskType::MoveDisk, $actor, input: [
                'storage_id' => $storage->id,
                'storage' => $storage->name,
                'from' => $server->storage?->name,
                'required_mib' => $requiredMib,
                'resume' => $server->storage_id === $storage->id,
                // File storages and LVM with volume chains keep it as qcow2, so it can take snapshots there.
                'format' => $storage->imageFormat(),
            ], allowedFrom: [ServerStatus::Active], guard: function (Server $current) use ($storage): void {
                if (($refusal = self::unavailable($current)) !== null) {
                    throw $refusal;
                }

                if (! self::targets($current)->contains(fn (Storage $target) => $target->is($storage))) {
                    throw new ProvisioningException('The disk cannot be moved to this storage: choose an available storage of the server\'s node that takes VM disks.');
                }
            });
        });
        $from = $task->input['from'] ?? null;

        AuditLog::record('server.disk_move_requested', $actor, $server, ['from' => $from, 'to' => $storage->name], $ipAddress);

        return $task;
    }
}
