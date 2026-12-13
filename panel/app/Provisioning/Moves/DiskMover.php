<?php

declare(strict_types=1);

namespace App\Provisioning\Moves;

use App\Enums\GuestType;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use Illuminate\Database\Eloquent\Collection;

/**
 * Moving a server's boot disk to another storage of its node, e.g. from a
 * full disk to an emptier one, or from a slow one to an SSD. Proxmox copies
 * it (`move_disk`, live while the VM runs) and deletes the old volume once
 * the copy is in use; the VM keeps its node, VMID, addresses and
 * configuration. A move_disk task (MoveDiskPipeline).
 */
final readonly class DiskMover
{
    public function __construct(private TaskRunner $tasks) {}

    /**
     * The storages of the server's node its disk can go to: available,
     * taking VM disks, not the one it is on.
     *
     * @return Collection<int, Storage>
     */
    public static function targets(Server $server): Collection
    {
        return Storage::query()
            ->where('node_id', $server->node_id)
            ->where('is_available', true)
            ->when($server->storage_id !== null, fn ($query) => $query->whereKeyNot($server->storage_id))
            ->orderBy('name')
            ->get()
            ->filter(fn (Storage $storage) => $storage->supportsVmDisks())
            ->values();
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
     * Queue the move of the server's boot disk to $storage.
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

        $free = $storage->freeBytes();

        if ($free !== null && $free < $server->disk_mib * 1024 * 1024) {
            throw new ProvisioningException('The storage :storage has too little free room for the server\'s disk.', ['storage' => $storage->name]);
        }

        $from = $server->storage?->name;
        $task = $this->tasks->start($server, TaskType::MoveDisk, $actor, input: [
            'storage_id' => $storage->id,
            'storage' => $storage->name,
            'from' => $from,
            // File storages keep it as qcow2, so it can take snapshots there.
            'format' => $storage->storesImageFiles() ? 'qcow2' : null,
        ], allowedFrom: [ServerStatus::Active]);

        AuditLog::record('server.disk_move_requested', $actor, $server, ['from' => $from, 'to' => $storage->name], $ipAddress);

        return $task;
    }
}
