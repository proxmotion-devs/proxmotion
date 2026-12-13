<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Models\Storage;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Stages\HasOwnDeadline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\ProxmoxClientFactory;
use RuntimeException;

/**
 * Moves a server's boot disk to another storage of its node (DiskMover).
 * Staged (docs/adr/0032): copying a large disk takes long, and no worker
 * waits for it. Proxmox's move_disk with `delete=1` copies the disk (live
 * while the VM runs) and deletes the old volume once the VM uses the copy;
 * a disk already on the target is not moved again.
 */
final readonly class MoveDiskPipeline implements HasOwnDeadline, StagedPipeline
{
    /** Disks take minutes to hours to copy. */
    public const int DEADLINE_MINUTES = 360;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private StageRunner $stages,
    ) {}

    public function stages(): array
    {
        return ['move', 'record'];
    }

    public function deadlineMinutes(): int
    {
        return self::DEADLINE_MINUTES;
    }

    public function runStage(Task $task, string $stage): ?int
    {
        return match ($stage) {
            'move' => $this->move($task),
            'record' => $this->record($task),
            default => throw new RuntimeException("Unknown stage {$stage}."),
        };
    }

    private function move(Task $task): ?int
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);
        $target = (string) ($task->input['storage'] ?? '');

        if ($task->stageValue('upid') === null) {
            $disk = BootDisk::fromConfig($qemu->config($server->vmid) ?? []) ?? throw new ProvisioningException('Could not find the boot disk of the VM.');

            if ($disk->storage === $target) {
                $task->completeStep('move_disk', 'The disk was already on its new storage.');

                return null;
            }

            // A task that still holds the VM (a backup, a migration) is waited for between runs.
            if ($client->tasks()->activeForVm($server->node->name, $server->vmid) !== []) {
                return 5;
            }

            $task->rememberForStage(['disk' => $disk->key]);
        }

        $delay = $this->stages->proxmoxTask(
            $task,
            $client,
            fn () => $qemu->moveDisk(
                $server->vmid,
                (string) $task->stageValue('disk'),
                $target,
                is_string($task->input['format'] ?? null) ? $task->input['format'] : null,
            ),
            timeoutSeconds: self::DEADLINE_MINUTES * 60,
            pollSeconds: 30,
        );

        if ($delay === null) {
            $task->completeStep('move_disk');
        }

        return $delay;
    }

    /** The server's disk is on its new storage now. */
    private function record(Task $task): null
    {
        $server = $task->server;
        $target = (string) ($task->input['storage'] ?? '');
        $qemu = $this->clients->forCluster($server->cluster)->qemu($server->node->name);
        $disk = BootDisk::fromConfig($qemu->config($server->vmid) ?? []);

        if ($disk?->storage !== $target) {
            throw new ProvisioningException('Proxmox finished the move, but the disk is not on :storage.', ['storage' => $target]);
        }

        $storage = Storage::query()->where('node_id', $server->node_id)->where('name', $target)->first();
        $server->forceFill(['storage_id' => $storage !== null ? $storage->id : $server->storage_id])->save();
        $task->completeStep('record_disk');

        return null;
    }
}
