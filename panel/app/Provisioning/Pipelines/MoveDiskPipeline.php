<?php

declare(strict_types=1);

namespace App\Provisioning\Pipelines;

use App\Jobs\StopProxmoxTask;
use App\Models\Server;
use App\Models\Storage;
use App\Models\Task;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Stages\HandlesDeadline;
use App\Provisioning\Stages\HasOwnDeadline;
use App\Provisioning\Stages\StagedPipeline;
use App\Provisioning\Stages\StageRunner;
use App\Provisioning\StaleVolumes;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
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
final readonly class MoveDiskPipeline implements HandlesDeadline, HasOwnDeadline, StagedPipeline
{
    /** How long a stopped move_disk is waited for at the deadline: Proxmox removes the half-made copy. */
    private const int STOP_SECONDS = 300;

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

    public static function isCloudInit(string $volume): bool
    {
        $id = explode(',', $volume, 2)[0];
        $parts = explode(':', $id, 2);

        if (count($parts) !== 2) {
            return false;
        }

        return preg_match('/^(?:\d+\/)?vm-\d+-cloudinit(?:\.(?:qcow2|raw|vmdk))?$/', $parts[1]) === 1;
    }

    public static function isSmallDisk(string $key, string $volume): bool
    {
        return in_array($key, ['efidisk0', 'tpmstate0'], true) || self::isCloudInit($volume);
    }

    /**
     * Total MiB required on $target to move every eligible volume of $config
     * that is not already located on $target.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws ProvisioningException when a non-small data disk has no readable size
     */
    public static function requiredMib(array $config, string $target, int $fallbackMib): int
    {
        $boot = BootDisk::fromConfig($config)?->key;
        $seen = [];
        $total = 0;

        foreach (self::volumes($config) as $key => $volume) {
            if (isset($seen[$volume]) || str_starts_with($volume, "{$target}:")) {
                continue;
            }

            $seen[$volume] = true;
            $raw = is_string($config[$key] ?? null) ? $config[$key] : $volume;
            $size = BootDisk::sizeMib($raw);

            if ($size !== null) {
                $total += max(1, $size);

                continue;
            }

            if (self::isSmallDisk($key, $volume)) {
                continue;
            }

            if ($key === $boot && $fallbackMib > 0) {
                $total += $fallbackMib;

                continue;
            }

            throw new ProvisioningException('Could not determine the size of disk :disk on Proxmox.', ['disk' => $key]);
        }

        return $total;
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

            // Also snapshots taken outside the panel (e.g. of an adopted VM): Proxmox keeps
            // their volumes, so nothing would be freed and old copies would stay behind.
            if (is_string($config['parent'] ?? null) && $config['parent'] !== '') {
                throw new ProvisioningException('The VM has snapshots on Proxmox. Delete them before moving its disks.');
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

            if ($task->stageValue('start_unknown') === true) {
                // A lost response does not authorize a second copy. Wait for the VM
                // to be idle, then use its configuration as the result of the request.
                $active = $client->tasks()->activeForVm($node, $server->vmid);
                if ($active !== []) {
                    foreach ($active as $operation) {
                        if ($operation->type === 'qmmove' && $operation->id === (string) $server->vmid && $operation->node === $node) {
                            // The normal deadline handler can now stop the copy if needed.
                            $task->rememberForStage(['upid' => $operation->value, 'start_unknown' => null]);
                            break;
                        }
                    }

                    return 15;
                }
                $config = $qemu->config($server->vmid) ?? [];
                if (! str_starts_with(self::volumes($config)[$key] ?? '', "{$target}:")) {
                    $this->failMove($client, $server, $key, $target);
                }
                $this->recordCopy($task, $client, $server, $key, $target, $config);
                $task->rememberForStage(['start_unknown' => null]);
                $queue = $this->next($task, $queue);

                continue;
            }

            if ($task->stageValue('upid') === null) {
                $config = $qemu->config($server->vmid) ?? [];
                $from = self::volumes($config)[$key] ?? null;

                if ($from === null || str_starts_with($from, "{$target}:")) {
                    $queue = $this->next($task, $queue);

                    continue;
                }

                // Proxmox keeps a cloud-init drive's name on the target, so one left
                // there by an earlier move (still in use by the VM) blocks it.
                if (self::isCloudInit($from) && ! $this->clearCloudInitOnTarget($client, $server, $node, $target, $config)) {
                    $this->failMove($client, $server, $key, $target);
                }

                $task->rememberForStage(['from' => $from]);
            }

            $small = self::isSmallDisk($key, (string) $task->stageValue('from'));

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
                    // Longer than the task's deadline, so deadlineExceeded() always stops a
                    // move that runs too long instead of this wait giving up on it first.
                    timeoutSeconds: (self::DEADLINE_MINUTES + 60) * 60,
                    pollSeconds: 30,
                );
            } catch (ProxmoxUnreachable $e) {
                if ($e->maybeSent && $task->stageValue('upid') === null) {
                    $task->rememberForStage(['start_unknown' => true]);

                    return 30;
                }

                // Not a refusal: the move may still be running, so the stage runs again
                // (StageRunner::retryAfterUnreachable()) until the task's deadline stops it.
                throw $e;
            } catch (ProxmoxException $e) {
                if ($small) {
                    $this->failMove($client, $server, $key, $target);
                }

                $this->recordBootStorage($client, $server);

                throw $e;
            }

            if ($delay !== null) {
                return $delay;
            }

            $this->recordCopy($task, $client, $server, $key, $target, $qemu->config($server->vmid) ?? []);
            $queue = $this->next($task, $queue);
        }

        $task->completeStep('move_disk', ($server->refresh()->stale_volumes ?? []) !== []
            ? 'An old copy is still in use by the running server; the panel deletes it at the server\'s next start or restart through the panel.'
            : null);

        return null;
    }

    private function failMove(ProxmoxClient $client, Server $server, string $key, string $target): never
    {
        $this->recordBootStorage($client, $server);

        throw new ProvisioningException(
            'Disk :disk stayed on its previous storage. Stop or restart the server, then retry the disk move to :storage from the panel.',
            ['disk' => $key, 'storage' => $target],
        );
    }

    /** @param array<string, mixed> $config */
    private function recordCopy(Task $task, ProxmoxClient $client, Server $server, string $key, string $target, array $config): void
    {
        $from = (string) $task->stageValue('from');
        // Record the boot disk even if a later disk fails.
        if (BootDisk::fromConfig($config)?->key === $key) {
            self::recordStorage($server, $target);
        }

        // A running VM can keep its old cloud-init drive in use until it restarts; a stopped one cannot.
        $status = $client->qemu($server->node->name)->status($server->vmid);
        $stopped = $status['status'] !== 'running';
        if (self::isCloudInit($from) && ! StaleVolumes::remove($client, $server->node->name, $from, $config, $stopped ? $server->vmid : null)) {
            StaleVolumes::remember($server, $from, $stopped ? null : $status['pid']);
        }
    }

    /**
     * Proxmox gives a cloud-init drive the same name on every storage, so one
     * left on the target by an earlier move blocks this one. Such drives of
     * the VM that its configuration does not name are deleted; false when
     * Proxmox refused (still in use by the running VM).
     *
     * @param  array<string, mixed>  $config
     */
    private function clearCloudInitOnTarget(ProxmoxClient $client, Server $server, string $node, string $target, array $config): bool
    {
        $volumes = array_filter(
            $client->nodes()->volumes($node, $target, $server->vmid),
            fn (string $volume) => self::isCloudInit($volume) && StaleVolumes::belongsTo($volume, $server->vmid),
        );

        // A copy the server left while it ran stays open until the VM restarts, also one
        // outside the panel (a new QEMU process); others are not open.
        $status = $client->qemu($node)->status($server->vmid);
        $open = array_column(array_filter(
            StaleVolumes::entries($server),
            fn (array $entry) => StaleVolumes::mayBeOpen($entry, $status),
        ), 'volume');

        foreach ($volumes as $volume) {
            if (! StaleVolumes::remove($client, $node, $volume, $config, in_array($volume, $open, true) ? null : $server->vmid)) {
                return false;
            }

            StaleVolumes::forget($server, $volume);
        }

        return true;
    }

    /** The server's boot disk is on $target: placement and moves read it from storage_id. */
    private static function recordStorage(Server $server, string $target): void
    {
        $storage = Storage::query()->where('node_id', $server->node_id)->where('name', $target)->first();

        if ($storage !== null) {
            $server->forceFill(['storage_id' => $storage->id])->save();
        }
    }

    /**
     * A disk move past its deadline: a move_disk still running is stopped
     * and waited for, so Proxmox never changes the VM's disks after the
     * panel gave up (the old volume stays in use until the copy is done,
     * so stopping loses nothing). Whatever has moved is recorded.
     */
    public function deadlineExceeded(Task $task, string $stage): void
    {
        $server = $task->server;
        $client = $this->clients->forCluster($server->cluster);
        $upid = $task->stageValue('upid');

        if ($stage === 'move' && is_string($upid)) {
            $upid = Upid::parse($upid);

            try {
                if (! $client->taskWaiter()->check($upid)) {
                    $client->tasks()->stop($upid);
                    $client->taskWaiter()->wait($upid, timeoutSeconds: self::STOP_SECONDS);
                }
            } catch (ProxmoxException) {
                // Stopped, failed or unreachable: the boot disk is read below.
            }
        }

        $this->recordBootStorage($client, $server);
    }

    /**
     * Before an administrator marks a disk move failed: a move_disk Proxmox
     * still runs is stopped in the queue. True while it may still run.
     */
    public function stillRunning(Task $task): bool
    {
        $upid = $task->stageValue('upid');

        if ($task->stageValue('start_unknown') === true) {
            // A lost follow-up job must not prevent an administrator from ending
            // an idle move. Keep the task open until the boot disk is known.
            $server = $task->server;
            $client = $this->clients->forCluster($server->cluster);
            try {
                $active = $client->tasks()->activeForVm($server->node->name, $server->vmid);
                if ($active !== []) {
                    foreach ($active as $operation) {
                        if ($operation->type === 'qmmove' && $operation->id === (string) $server->vmid && $operation->node === $server->node->name) {
                            $task->rememberForStage(['upid' => $operation->value, 'start_unknown' => null]);
                            StopProxmoxTask::dispatch($server->cluster_id, $operation->value);
                            break;
                        }
                    }

                    return true;
                }
                $disk = BootDisk::fromConfig($client->qemu($server->node->name)->config($server->vmid) ?? []);
                if ($disk?->storage === null) {
                    return true;
                }
                self::recordStorage($server, $disk->storage);

                return false;
            } catch (ProxmoxException) {
                return true;
            }
        }

        if ($task->stage !== 'move' || ! is_string($upid)) {
            return false;
        }

        $client = $this->clients->forCluster($task->server->cluster);

        try {
            if (! $client->taskWaiter()->check(Upid::parse($upid))) {
                StopProxmoxTask::dispatch($task->server->cluster_id, $upid);

                return true;
            }
        } catch (ProxmoxUnreachable) {
            return true;
        } catch (ProxmoxException) {
            // Failed or stopped: nothing runs any more.
        }

        // Abandoned now: the boot disk may have moved before the move stopped.
        $this->recordBootStorage($client, $task->server);

        return false;
    }

    /** Record where the boot disk of the server's VM is now, if Proxmox says. */
    private function recordBootStorage(ProxmoxClient $client, Server $server): void
    {
        try {
            $disk = BootDisk::fromConfig($client->qemu($server->node->name)->config($server->vmid) ?? []);
        } catch (ProxmoxException) {
            return;
        }

        if ($disk?->storage !== null) {
            self::recordStorage($server, $disk->storage);
        }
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

    /** Verify every attached disk, even when Proxmox reported success. */
    private function record(Task $task): null
    {
        $server = $task->server;
        $target = (string) ($task->input['storage'] ?? '');
        $client = $this->clients->forCluster($server->cluster);
        $qemu = $client->qemu($server->node->name);
        $config = $qemu->config($server->vmid) ?? [];
        $disk = BootDisk::fromConfig($config);

        if ($disk?->storage !== $target) {
            throw new ProvisioningException('Proxmox finished the move, but the disk is not on :storage.', ['storage' => $target]);
        }

        foreach (self::volumes($config) as $key => $volume) {
            if (! str_starts_with($volume, "{$target}:")) {
                $this->failMove($client, $server, $key, $target);
            }
        }

        self::recordStorage($server, $target);
        $task->completeStep('record_disk');

        return null;
    }
}
