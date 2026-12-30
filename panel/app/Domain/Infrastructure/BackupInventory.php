<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Proxmox\Data\BackupVolume;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use App\Support\Time\PanelTime;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Compares the panel's backups with what their storages list, once an hour
 * (docs/adr/0107): gone ones, and on a Proxmox Backup Server whether the last
 * verification passed. Never verifies, protects or deletes one.
 */
final class BackupInventory
{
    public const int INTERVAL_MINUTES = 60;

    /**
     * @param  array<string, Node>  $nodes  the online nodes by name
     * @return list<array{0: string, 1?: array<string, string|int>}> the lines of new problems
     */
    public static function read(Cluster $cluster, ProxmoxClient $client, array $nodes): array
    {
        $online = [];
        foreach ($nodes as $node) {
            $online[$node->id] = $node;
        }

        $places = Backup::query()->where('cluster_id', $cluster->id)->distinct()->orderBy('storage')->get(['storage', 'node_id'])->groupBy('storage');
        $lines = [];

        foreach ($places as $name => $rows) {
            $readers = array_filter($online, fn (Node $node): bool => $node->storages->contains(
                fn ($storage): bool => $storage->name === $name && $storage->is_available && $storage->supportsBackups(),
            ));
            $shared = array_filter($readers, fn (Node $node): bool => $node->storages->contains(
                fn ($storage): bool => $storage->name === $name && $storage->is_shared,
            ));

            if ($shared !== []) {
                $reader = reset($shared);
                array_push($lines, ...self::readStorage($cluster, $client, $reader, (string) $name, true));

                continue;
            }

            foreach (array_intersect_key($readers, array_flip($rows->pluck('node_id')->filter()->all())) as $reader) {
                array_push($lines, ...self::readStorage($cluster, $client, $reader, (string) $name, false));
            }
        }

        return $lines;
    }

    /** Whether a backup of the cluster needs attention: its notice lasts as long. */
    public static function unhealthy(Cluster $cluster): bool
    {
        return Backup::query()->where('cluster_id', $cluster->id)
            ->where(fn ($query) => $query->whereNotNull('missing_since')->orWhere('verified', false))->exists();
    }

    /** @return list<array{0: string, 1?: array<string, string|int>}> */
    private static function readStorage(Cluster $cluster, ProxmoxClient $client, Node $node, string $storage, bool $shared): array
    {
        $key = "backup-inventory:{$cluster->id}:{$storage}".($shared ? '' : ":{$node->id}");
        if (! Cache::add($key, true, now()->addMinutes(self::INTERVAL_MINUTES)->subSeconds(30))) {
            return [];
        }

        // Backups recorded after this moment may be missing from the answer.
        $asked = now();
        $lines = [];

        try {
            $volumes = $client->nodes()->backups($node->name, $storage);
            $listed = [];
            foreach ($volumes as $volume) {
                $listed[$volume->volume] = $volume;
            }

            /** @var array<int, bool> $visible whether the token would see backups of the VM */
            $visible = [];
            Backup::query()->where('cluster_id', $cluster->id)->where('storage', $storage)
                ->when(! $shared, fn ($query) => $query->where('node_id', $node->id))
                ->where('created_at', '<', $asked)
                ->with('server')
                ->chunkById(500, function (Collection $backups) use ($client, $listed, $asked, &$lines, &$visible): void {
                    foreach ($backups as $backup) {
                        $line = self::update($backup, $listed[$backup->volume] ?? null, $asked, function (int $vmid) use ($client, &$visible): bool {
                            return $visible[$vmid] ??= in_array('VM.Backup', $client->access()->privilegesOn("/vms/{$vmid}"), true);
                        });
                        if ($line !== null) {
                            $lines[] = $line;
                        }
                    }
                });

            return $lines;
        } catch (ProxmoxException) {
            // What was known stays. Tried again at the next sync.
            Cache::forget($key);

            // What was recorded before the failure is told now: it is not new next time.
            return $lines;
        }
    }

    /** A task deletes the volume first and its row after it. */
    private static function beingDeleted(Backup $backup): bool
    {
        return $backup->server->tasks()->whereIn('status', [TaskStatus::Queued, TaskStatus::Running])->exists()
            || Backup::query()->whereKey($backup->id)->doesntExist();
    }

    /**
     * @param  Closure(int): bool  $visible
     * @return array{0: string, 1: array<string, string|int>}|null
     */
    private static function update(Backup $backup, ?BackupVolume $volume, CarbonInterface $asked, Closure $visible): ?array
    {
        $server = $backup->server;
        $replace = [
            'server' => $backup->hostname,
            'time' => $backup->created_at === null ? '' : PanelTime::local($backup->created_at)->format('Y-m-d H:i'),
            'storage' => $backup->storage,
            'network_nodes' => (string) $server->node_id,
        ];

        if ($volume !== null) {
            $failed = $volume->verified === false && $backup->verified !== false;
            $backup->forceFill([
                'checked_at' => $asked,
                'missing_since' => null,
                'verified' => $volume->verified,
                'is_encrypted' => $volume->encrypted,
                'is_protected' => $volume->protected,
                'size_bytes' => $volume->sizeBytes ?? $backup->size_bytes,
            ])->save();

            return $failed ? ['The backup of :server from :time on storage :storage failed its verification.', $replace] : null;
        }

        // Proxmox lists only backups of VMs the token may back up. Absence proves nothing for a
        // terminated or moved server, nor for a VM that left the pool.
        if ($server->status === ServerStatus::Terminated || $server->cluster_id !== $backup->cluster_id || $server->vmid !== $backup->vmid
            || ($backup->missing_since === null && (! $visible($backup->vmid) || self::beingDeleted($backup)))) {
            return null;
        }

        $new = $backup->missing_since === null;
        $backup->forceFill(['checked_at' => $asked, 'missing_since' => $backup->missing_since ?? $asked])->save();

        return $new ? ['The backup of :server from :time is no longer on storage :storage.', $replace] : null;
    }
}
