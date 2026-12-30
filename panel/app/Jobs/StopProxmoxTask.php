<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Errors\OperationErrors;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\Task;
use App\Proxmox\Data\BackupVolume;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Stops a Proxmox task an administrator cancelled, such as a running backup
 * (docs/adr/0051 §4). It holds the VM's lock until it ends, so the server's
 * next operation waits for it otherwise.
 *
 * For a backup task that ended without recording its backup, it also
 * deletes the archive vzdump wrote anyway: a cancel that lands just as
 * vzdump finishes (verified 2026-12-11, PVE 9.3.1) would otherwise leave an
 * archive on the storage that the panel never lists. The archive is found
 * by the backup's uuid in its notes, and only while no backup records it.
 */
class StopProxmoxTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 30;

    public int $timeout = 300;

    private const int RETRY_SECONDS = 30;

    private const int SLOW_RETRY_SECONDS = 120;

    private const int FAST_ATTEMPTS = 10;

    /** How long a delete of the archive is waited for. */
    private const int DELETE_SECONDS = 120;

    /**
     * @param  array{node: string, storage: string, vmid: int, uuid: string, server_uuid?: string}|null  $backup  the backup whose archive to delete once vzdump has ended
     */
    public function __construct(public int $clusterId, public string $upid, public ?array $backup = null) {}

    /**
     * Stop the vzdump of a create_backup task, $upid, and delete the archive
     * it leaves unless a backup records it.
     */
    public static function forBackup(Task $task, string $upid): void
    {
        self::dispatch($task->server->cluster_id, $upid, [
            'node' => Upid::parse($upid)->node,
            'storage' => (string) ($task->input['storage'] ?? ''),
            'vmid' => (int) $task->server->vmid,
            'uuid' => (string) ($task->input['backup'] ?? ''),
            'server_uuid' => $task->server->uuid,
        ]);
    }

    public function handle(ProxmoxClientFactory $clients): void
    {
        $cluster = Cluster::query()->find($this->clusterId);

        if ($cluster === null) {
            return;
        }

        $client = $clients->forCluster($cluster);
        $upid = Upid::parse($this->upid);

        try {
            if ($this->backup === null) {
                $client->tasks()->stop($upid);

                return;
            }

            // Looked at again until vzdump has ended: only then is its archive final.
            if ($client->tasks()->status($upid)['running']) {
                $client->tasks()->stop($upid);

                if (! $this->retry()) {
                    Log::warning('A cancelled backup was still running after every attempt to stop it; its archive was not looked for.', [
                        'upid' => $this->upid,
                        'backup' => $this->backup['uuid'],
                    ]);
                }

                return;
            }

            $backup = $this->backup;
            $this->reportLeftLock($client, $backup);
            $this->discardArchive($client, $backup);
        } catch (ProxmoxException $e) {
            // The node did not answer for a moment: try again later.
            if (! $this->retry()) {
                Log::warning('A cancelled Proxmox task could not be stopped or its backup archive deleted.', [
                    'upid' => $this->upid,
                    'backup' => $this->backup['uuid'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Only root may unlock a VM, so an administrator has to know of a lock
     * that the stopped backup left: everything else on the server fails until then.
     *
     * @param  array{node: string, storage: string, vmid: int, uuid: string, server_uuid?: string}  $backup
     */
    private function reportLeftLock(ProxmoxClient $client, array $backup): void
    {
        $server = Server::query()->where('uuid', $backup['server_uuid'] ?? '')->first();

        if ($server === null || $server->vmid !== $backup['vmid']) {
            return;
        }

        try {
            $locked = ($client->qemu($backup['node'])->config($backup['vmid'])['lock'] ?? null) === 'backup'
                && $client->tasks()->activeForVm($backup['node'], $backup['vmid']) === [];
        } catch (ProxmoxRequestFailed) {
            // The VM is gone or on another node by now.
            return;
        }

        if ($locked) {
            app(OperationErrors::class)->backupLeftLock($server);
        }
    }

    private function retry(): bool
    {
        if ($this->attempts() >= $this->tries) {
            return false;
        }

        $this->release($this->attempts() <= self::FAST_ATTEMPTS ? self::RETRY_SECONDS : self::SLOW_RETRY_SECONDS);

        return true;
    }

    /**
     * @param  array{node: string, storage: string, vmid: int, uuid: string, server_uuid?: string}  $backup
     */
    private function discardArchive(ProxmoxClient $client, array $backup): void
    {
        if ($backup['uuid'] === '' || $backup['storage'] === '' || Backup::query()->where('uuid', $backup['uuid'])->exists()) {
            return;
        }

        $prefix = "Proxmotion backup {$backup['uuid']} of ";
        $serverUuid = $backup['server_uuid'] ?? null;
        $suffix = is_string($serverUuid) && $serverUuid !== '' ? " (server {$serverUuid})" : null;

        $volumes = array_filter(
            $client->nodes()->backups($backup['node'], $backup['storage'], $backup['vmid']),
            fn (BackupVolume $volume) => str_starts_with($volume->notes, $prefix)
                && ($suffix === null || str_ends_with(rtrim($volume->notes), $suffix)),
        );

        foreach ($volumes as $volume) {
            $task = $client->nodes()->deleteVolume($backup['node'], $backup['storage'], $volume->volume);

            if ($task !== null) {
                $client->taskWaiter()->wait($task, timeoutSeconds: self::DELETE_SECONDS);
            }

            Log::info('Deleted the archive of a backup that ended without being recorded.', ['backup' => $backup['uuid'], 'volume' => $volume->volume]);
        }
    }
}
