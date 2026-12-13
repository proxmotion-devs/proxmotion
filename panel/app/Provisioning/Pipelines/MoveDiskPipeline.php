<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Models\Storage;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Stages\HasOwnDeadline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\StaleVolumes;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use RuntimeException;

/**
 * Moves every disk of a server's VM to another storage of its node
 * (DiskMover), as a migration would: its disks, EFI disk, TPM state and
 * cloud-init drive, one after another. Staged (docs/adr/0032): copying a
 * large disk takes long, and no worker waits for it. Proxmox's move_disk
 * with `delete=1` copies a disk (live while the VM runs) and deletes the
 * old volume once the VM uses the copy; disks already on the target are
 * left alone.
 *
 * The cloud-init drive keeps its contents, so cloud-init sees the same
 * instance and keeps the SSH host keys (verified PVE 9.3.1, 2026-12-13).
 * Proxmox copies it instead of mirroring it, and cannot delete the old one
 * while the running VM has it open: that one is deleted at the next
 * restart through the panel (StaleVolumes).
 */
final readonly class MoveDiskPipeline implements HasOwnDeadline, StagedPipeline
{
    /** Disks take minutes to hours to copy. */
    public const int DEADLINE_MINUTES = 360;

    /** Config keys of disks: data disks, the EFI disk and the TPM state. */
    private const string DISK_KEY = '/^((scsi|virtio|sata|ide)\d+|efidisk0|tpmstate0)$/';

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

    /**
     * The VM's volumes by config key: disks, EFI disk, TPM state and the
     * cloud-init drive, not CD-ROMs with an ISO, passed-through devices or
     * empty drives. The cloud-init drive comes last, the boot disk first.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string> config key => volume id
     */
    public static function volumes(array $config): array
    {
        $volumes = [];
        $boot = BootDisk::fromConfig($config)?->key;

        foreach ($config as $key => $value) {
            if (! is_string($value) || preg_match(self::DISK_KEY, $key) !== 1 || preg_match('/^([^:,\/]+):([^,]+)/', $value, $volume) !== 1) {
                continue;
            }

            if (str_contains($value, 'media=cdrom') && ! self::isCloudInit($value)) {
                continue;
            }

            $volumes[$key] = "{$volume[1]}:{$volume[2]}";
        }

        uksort($volumes, fn (string $a, string $b) => self::order($a, $volumes[$a], $boot) <=> self::order($b, $volumes[$b], $boot) ?: strcmp($a, $b));

        return $volumes;
    }

    private static function isCloudInit(string $volume): bool
    {
        return str_contains($volume, 'cloudinit');
    }

    private static function order(string $key, string $volume, ?string $boot): int
    {
        return match (true) {
            $key === $boot => 0,
            self::isCloudInit($volume) => 3,
            in_array($key, ['efidisk0', 'tpmstate0'], true) => 2,
            default => 1,
        };
    }

    private function move(Task $task): ?int
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $node = $server->node->name;
        $qemu = $client->qemu($node);
        $target = (string) ($task->input['storage'] ?? '');
        $queue = $task->stageValue('queue');

        if (! is_array($queue)) {
            // A task that still holds the VM (a backup, a migration) is waited for between runs.
            if ($client->tasks()->activeForVm($node, $server->vmid) !== []) {
                return 5;
            }

            $config = $qemu->config($server->vmid) ?? throw new ProvisioningException('Could not find the boot disk of the VM.');

            if (BootDisk::fromConfig($config) === null) {
                throw new ProvisioningException('Could not find the boot disk of the VM.');
            }

            $queue = array_keys(array_filter(self::volumes($config), fn (string $volume) => ! str_starts_with($volume, "{$target}:")));
            $task->rememberForStage(['queue' => $queue === [] ? ['-'] : $queue]);

            if ($queue === []) {
                $task->completeStep('move_disk', 'The disks were already on their new storage.');

                return null;
            }
        }

        $queue = array_values(array_filter($queue, fn (mixed $key) => is_string($key) && $key !== '-'));

        while ($queue !== []) {
            $key = $queue[0];

            if ($task->stageValue('upid') === null) {
                $config = $qemu->config($server->vmid) ?? [];
                $from = self::volumes($config)[$key] ?? null;

                if ($from === null || str_starts_with($from, "{$target}:")) {
                    $queue = $this->next($task, $queue);

                    continue;
                }

                // Proxmox keeps a cloud-init drive's name on the target, so one left
                // there by an earlier move (still in use by the VM) blocks it.
                if (self::isCloudInit($from) && ! StaleVolumes::remove($client, $node, $target.':'.substr($from, strpos($from, ':') + 1), $config)) {
                    $task->rememberForStage(['skipped' => true]);
                    $queue = $this->next($task, $queue);

                    continue;
                }

                $task->rememberForStage(['from' => $from]);
            }

            $small = in_array($key, ['efidisk0', 'tpmstate0'], true) || self::isCloudInit((string) $task->stageValue('from'));

            try {
                $delay = $this->stages->proxmoxTask(
                    $task,
                    $client,
                    fn () => $qemu->moveDisk(
                        $server->vmid,
                        $key,
                        $target,
                        // The TPM state is always raw; the cloud-init drive keeps its format.
                        $small ? null : (is_string($task->input['format'] ?? null) ? $task->input['format'] : null),
                    ),
                    timeoutSeconds: self::DEADLINE_MINUTES * 60,
                    pollSeconds: 30,
                );
            } catch (ProxmoxException $e) {
                // The server works as before with a small disk where it was (e.g. a TPM state
                // Proxmox moves only while the VM is stopped); a disk it boots from has to move.
                if (! $small) {
                    throw $e;
                }

                report($e);
                $task->rememberForStage(['skipped' => true]);
                $queue = $this->next($task, $queue);

                continue;
            }

            if ($delay !== null) {
                return $delay;
            }

            // The old volume of a running VM's cloud-init drive stays in use until it restarts.
            $from = (string) $task->stageValue('from');

            if (! StaleVolumes::remove($client, $node, $from, $qemu->config($server->vmid) ?? [])) {
                StaleVolumes::remember($server, $from);
            }

            $queue = $this->next($task, $queue);
        }

        $task->completeStep('move_disk', match (true) {
            (bool) $task->stageValue('skipped') => 'Some small disks (EFI disk, TPM state or cloud-init drive) stayed where they were because Proxmox refused to move them now; the server works as before.',
            ($server->refresh()->stale_volumes ?? []) !== [] => 'An old copy is still in use by the running server; the panel deletes it at the server\'s next start or restart through the panel.',
            default => null,
        });

        return null;
    }

    /**
     * Go on with the next disk of the queue.
     *
     * @param  list<string>  $queue
     * @return list<string>
     */
    private function next(Task $task, array $queue): array
    {
        array_shift($queue);
        $task->rememberForStage(['queue' => $queue === [] ? ['-'] : $queue, 'upid' => null, 'upid_deadline' => null, 'from' => null]);

        return $queue;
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
