<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Notifications\AdminNotifier;
use App\Domain\Settings\PanelSettings;
use App\Enums\NotificationEvent;
use App\Enums\SmartState;
use App\Enums\StorageHealth;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\NetworkStorage;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Models\SanLun;
use App\Models\Server;
use App\Models\Storage;
use App\Proxmox\Data\DirectoryMount;
use App\Proxmox\Data\DiskInfo;
use App\Proxmox\Data\DiskSmart;
use App\Proxmox\Data\StorageConfig;
use App\Proxmox\Data\ThinPoolInfo;
use App\Proxmox\Data\VolumeGroupInfo;
use App\Proxmox\Data\ZfsPoolInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Reads the health of a cluster's storages after its sync (docs/adr/0047):
 * the storage configuration, the zpools, thin pools and physical disks of
 * each online node, and the Ceph cluster Proxmox manages. What cannot be read
 * never fails the sync and keeps its last known state; node reads that failed
 * are recorded on the node. Administrators get one mail per cluster when
 * something got worse.
 */
final readonly class StorageHealthCollector
{
    /**
     * SMART changes slowly and smartctl reads every disk, so disks are read at
     * most this often per node (Panel settings → Monitoring, at least 10 minutes).
     */
    public static function diskIntervalMinutes(): int
    {
        return max(10, (int) PanelSettings::get('disk_read_minutes'));
    }

    public function __construct(private AdminNotifier $notifier) {}

    /**
     * @param  array<string, Node>  $nodes  the synced nodes by name
     * @param  list<string>  $online  names of the nodes that answered
     */
    public function collect(Cluster $cluster, ProxmoxClient $client, array $nodes, array $online): void
    {
        EloquentCollection::make(array_values($nodes))->loadMissing(['storages', 'disks']);

        $check = StorageHealthCheck::fromSettings();
        $configs = $this->configs($client);
        $shares = $configs === null ? [] : NetworkStorages::store($cluster, $configs);
        $occupied = $shares === [] ? [] : Server::query()->occupying()->where('cluster_id', $cluster->id)
            ->whereNotNull('storage_id')->distinct()->pluck('storage_id')->flip()->all();
        $lost = [];
        $outages = [];
        $criticalOutage = false;

        /** @var list<array{0: string, 1?: array<string, string|int>}> $lines */
        $lines = [];
        array_push($lines, ...CephInventory::read($cluster, $client, $nodes, $online, $configs));
        self::recordConfigs($nodes, $configs);
        /** @var array<string, array{rank: int, lines: list<array{0: string, 1?: array<string, string|int>}>}> $shared shared storages appear once per node, but are mailed once: from the node that sees them worst */
        $shared = [];

        foreach ($nodes as $name => $node) {
            $isOnline = in_array($name, $online, true);
            $pools = $isOnline ? $this->readNode($client, $node, $check, $lines, $configs) : null;

            foreach ($node->storages as $storage) {
                $storageLines = [];
                $share = $shares[$storage->name] ?? null;
                if ($share !== null || $storage->isNetworkShare()) {
                    if ($configs === null) {
                        continue;
                    }

                    $this->judgeNetwork($storage, $share, $node, $isOnline, isset($occupied[$storage->id]), $check, $storageLines);
                    foreach ($storageLines as $index => $line) {
                        $storageLines[$index][1]['network_nodes'] = (string) $node->id;
                    }
                    if ($share !== null && $isOnline && $storage->unavailable_since !== null && $storage->health->rank() > 0) {
                        $criticalOutage = $criticalOutage || $storage->health === StorageHealth::Critical;
                        $lost[$storage->name][] = $node->id;
                        if ($storageLines !== []) {
                            $outages[$storage->name][] = $storageLines;
                        }

                        continue;
                    }
                } else {
                    $this->judgeStorage($storage, $configs, $pools, $cluster->ceph_health, $check, $storageLines, $node);
                }

                if ($storageLines === []) {
                    continue;
                }

                if (! $storage->is_shared && $share === null) {
                    array_push($lines, ...$storageLines);
                } elseif (! isset($shared[$storage->name]) || $storage->health->rank() > $shared[$storage->name]['rank']) {
                    $shared[$storage->name] = ['rank' => $storage->health->rank(), 'lines' => $storageLines];
                }
            }
        }

        $running = array_intersect_key($nodes, array_flip($online));
        array_push($lines, ...SanInventory::read($client, $running, $configs, $check));
        array_push($lines, ...BackupInventory::read($cluster, $client, $running));

        $networkOnly = $outages !== [] && $lines === [] && $shared === [];
        foreach ($outages as $name => $reports) {
            $allowed = array_filter($online, fn (string $node): bool => $shares[$name]->allows($nodes[$node]));
            if (count($allowed) > 1 && count($lost[$name]) === count($allowed)) {
                $lines[] = ['Storage :storage is unreachable from all online nodes (:count).', [
                    'storage' => $name, 'count' => count($allowed), 'network_nodes' => implode(',', $lost[$name]),
                ]];
            } else {
                foreach ($reports as $report) {
                    array_push($lines, ...$report);
                }
            }
        }

        foreach ($shared as $report) {
            array_push($lines, ...$report['lines']);
        }

        if ($lines !== []) {
            $this->notifier->storageUnhealthy($cluster, $lines, $networkOnly
                ? ($criticalOutage ? StorageHealth::Critical : StorageHealth::Warning)
                : null);
        } elseif (! self::unhealthy($cluster)) {
            $this->notifier->recovered(NotificationEvent::StorageUnhealthy, "cluster:{$cluster->id}");
        }
    }

    /**
     * What only the storage's definition says (docs/adr/0107).
     *
     * @param  array<string, Node>  $nodes
     * @param  array<string, StorageConfig>|null  $configs
     */
    private static function recordConfigs(array $nodes, ?array $configs): void
    {
        foreach ($configs === null ? [] : $nodes as $node) {
            foreach ($node->storages as $storage) {
                $config = $configs[$storage->name] ?? null;
                if ($config !== null) {
                    $storage->forceFill([
                        'volume_chains' => $config->volumeChains,
                        'datastore' => $config->type !== 'pbs' || $config->datastore === null ? null
                            : $config->datastore.($config->namespace === null ? '' : "/{$config->namespace}"),
                    ])->save();
                }
            }
        }
    }

    private static function unhealthy(Cluster $cluster): bool
    {
        $bad = [StorageHealth::Warning, StorageHealth::Critical];
        $nodes = $cluster->nodes()->pluck('id');

        // One that is lost still counts while the panel uses it; only shares keep since when.
        return Storage::query()->whereIn('node_id', $nodes)->whereIn('health', $bad)
            ->where(fn (Builder $query) => $query->where('is_available', true)->orWhereNotNull('unavailable_since')
                ->orWhere('use_for_servers', true)->orWhere('use_for_backups', true))->exists()
            || NodeDisk::query()->whereIn('node_id', $nodes)->where('is_present', true)->whereIn('health', $bad)->exists()
            || SanLun::query()->whereIn('node_id', $nodes)->whereIn('health', $bad)->exists()
            || in_array(StorageHealthCheck::ceph($cluster->ceph_health), $bad, true)
            || BackupInventory::unhealthy($cluster);
    }

    /**
     * @return array<string, StorageConfig>|null null when it could not be read
     */
    private function configs(ProxmoxClient $client): ?array
    {
        try {
            return collect($client->cluster()->storageConfigs())->keyBy('name')->all();
        } catch (ProxmoxException) {
            return null;
        }
    }

    /**
     * Reads the node's pools, and its disks when they are due, and stores its disks.
     *
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines
     * @param  array<string, StorageConfig>|null  $configs
     * @return array{zfs: array<string, ZfsPoolInfo>, thin: array<string, ThinPoolInfo>}|null null when they could not be read
     */
    private function readNode(ProxmoxClient $client, Node $node, StorageHealthCheck $check, array &$lines, ?array $configs = null): ?array
    {
        $diskKey = "storage-health:disks:{$node->id}";
        $readDisks = Cache::add($diskKey, true, now()->addMinutes(self::diskIntervalMinutes()));

        try {
            $disks = $readDisks ? $client->nodes()->disks($node->name) : null;
            $zfs = $client->nodes()->zfsPools($node->name);
            $thin = $client->nodes()->thinPools($node->name);
        } catch (ProxmoxException $e) {
            // Tried again at the next sync.
            Cache::forget($diskKey);
            $node->forceFill(['disk_health_error' => Str::limit($e->getMessage(), 490)])->save();

            return null;
        }

        $node->forceFill(['disk_health_error' => null])->save();

        if ($disks !== null) {
            $this->storeDisks($client, $node, $disks, $check, $lines);
        }

        try {
            if ($disks === null) {
                NodePools::store($node, $zfs, $configs, $check);
            } else {
                $groups = $client->nodes()->volumeGroups($node->name);
                $mounts = $client->nodes()->directoryMounts($node->name);
                $details = [];
                foreach ($zfs as $pool) {
                    try {
                        $details[$pool->name] = $client->nodes()->zfsPoolDetails($node->name, $pool->name);
                    } catch (ProxmoxException $e) {
                        report($e);
                    }
                }
                $devices = NodePools::store($node, $zfs, $configs, $check, compact('groups', 'thin', 'mounts', 'details'));

                if ($configs !== null) {
                    $this->mapDisks($node, $configs, $devices, $groups, $mounts);
                }
            }
        } catch (ProxmoxException $e) {
            report($e);
        }

        return [
            'zfs' => collect($zfs)->keyBy('name')->all(),
            'thin' => collect($thin)->keyBy(fn (ThinPoolInfo $pool) => "{$pool->volumeGroup}/{$pool->name}")->all(),
        ];
    }

    /**
     * Reuse the pool inventory for the physical disk layout.
     *
     * @param  array<string, StorageConfig>  $configs
     * @param  array<string, list<string>>  $zfs
     * @param  list<VolumeGroupInfo>  $groups
     * @param  list<DirectoryMount>  $mounts
     */
    private function mapDisks(Node $node, array $configs, array $zfs, array $groups, array $mounts): void
    {
        $layout = ['vgs' => [], 'zfs' => $zfs, 'mounts' => []];
        foreach ($groups as $group) {
            $layout['vgs'][$group->name] = $group->devices;
        }
        foreach ($mounts as $mount) {
            if ($mount->device !== null) {
                $layout['mounts'][$mount->path] = $mount->device;
            }
        }

        /** @var list<array{devpath: string, serial: string|null}> $disks */
        $disks = $node->disks()->where('is_present', true)->get(['devpath', 'serial'])
            ->map(fn (NodeDisk $disk) => ['devpath' => $disk->devpath, 'serial' => $disk->serial])->values()->all();

        foreach ($node->storages as $storage) {
            $config = $configs[$storage->name] ?? null;
            if ($config === null) {
                continue;
            }
            $mapped = StorageDisks::resolve($config, $layout, $disks);
            $storage->forceFill([
                'disk_backing' => $mapped['backing'],
                'disk_devpaths' => $mapped['devpaths'],
                'disk_guessed' => $mapped['guessed'],
            ])->save();
        }
    }

    /**
     * The disk's temperature and counters from SMART (docs/adr/0059 §2, 0101).
     * Disks without a SMART result (behind RAID controllers, USB) and virtual
     * disks are not asked; one that fails or times out never stops the sync.
     *
     * @return array{SmartState, DiskSmart|null}
     */
    private function smart(ProxmoxClient $client, Node $node, DiskInfo $info): array
    {
        if (! StorageHealthCheck::hasRealSmart($info->smart, $info->model) || $info->type === 'usb') {
            return [SmartState::Unsupported, null];
        }

        try {
            return [SmartState::Read, $client->nodes()->smart($node->name, $info->devpath)];
        } catch (ProxmoxException) {
            return [SmartState::Failed, null];
        }
    }

    /**
     * Disks are matched by serial number, which stays when Linux renames a
     * device after a reboot or a removed disk; by device path without one, or
     * when several disks report the same serial (placeholders, some RAID and
     * NVMe controllers), so one row never takes another disk's place.
     *
     * @param  list<DiskInfo>  $disks
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines
     */
    private function storeDisks(ProxmoxClient $client, Node $node, array $disks, StorageHealthCheck $check, array &$lines): void
    {
        $existing = $node->disks;
        $incomingSerials = array_count_values(array_filter(array_map(fn (DiskInfo $info) => $info->serial, $disks), is_string(...)));
        $existingSerials = $existing->countBy(fn (NodeDisk $disk) => DiskInfo::serial($disk->serial) ?? '');
        // Whatever the first reading finds was there before the panel looked.
        $known = $existing->isNotEmpty();
        /** @var array<int, true> $claimed */
        $claimed = [];

        foreach ($disks as $info) {
            $serial = $info->serial;
            $unique = $serial !== null && ($incomingSerials[$serial] ?? 0) === 1 && ($existingSerials[$serial] ?? 0) <= 1;
            $match = $unique
                ? $existing->first(fn (NodeDisk $disk) => ! isset($claimed[$disk->id]) && DiskInfo::serial($disk->serial) === $serial)
                : null;
            // By its path, but never a row that names another disk by a serial of its own.
            $match ??= $existing->first(fn (NodeDisk $disk) => ! isset($claimed[$disk->id])
                && $disk->devpath === $info->devpath
                && (($known = DiskInfo::serial($disk->serial)) === null || $known === $serial || ($existingSerials[$known] ?? 0) > 1 || ($incomingSerials[$known] ?? 0) > 1));

            /** @var NodeDisk $disk */
            $disk = $match ?? $node->disks()->make();

            if ($disk->exists) {
                $claimed[$disk->id] = true;
            }

            $before = $disk->exists ? $disk->health : StorageHealth::Unknown;
            $isNew = ! $disk->exists;
            $returned = $disk->exists && ! $disk->is_present;
            [$state, $smart] = $this->smart($client, $node, $info);
            $temperature = $smart?->temperatureCelsius;
            // One failed reading does not end a warning: the last counters still stand.
            $details = $state === SmartState::Failed ? $disk->smart_details : $smart?->details;
            [$health, $problems] = $check->disk($info->smart, $info->wearout, previous: $before, model: $info->model, temperature: $temperature, pendingSectors: $details['pending_sectors'] ?? null);

            $disk->forceFill([
                'devpath' => $info->devpath,
                'vendor' => $info->vendor,
                'model' => $info->model,
                'serial' => $info->serial,
                'type' => $info->type,
                'size_bytes' => $info->sizeBytes,
                'used' => $info->used,
                'smart' => $info->smart,
                'wearout' => $info->wearout,
                'temperature_celsius' => $temperature,
                'health' => $health,
                'health_problems' => $problems,
                'is_present' => true,
                'missing_since' => null,
                'smart_state' => $state,
                // What could not be read this time keeps the last counters and their time.
                ...($state === SmartState::Failed ? [] : [
                    'smart_read_at' => $smart === null ? null : now(),
                    'smart_details' => $smart === null || $smart->details === [] ? null : $smart->details,
                ]),
                ...(($isNew && $known) || $returned ? ['appeared_at' => now()] : []),
            ])->save();

            if (($isNew && $known) || $returned) {
                self::record('node_disk.appeared', $disk, $node);
            }

            $claimed[$disk->id] = true;
            $this->reportDisk($lines, $before, $disk, $node);
        }

        // A disk that vanished may have failed: kept and shown until an administrator forgets it.
        foreach ($existing->reject(fn (NodeDisk $disk) => isset($claimed[$disk->id])) as $disk) {
            $before = $disk->health;
            [$health, $problems] = $check->disk($disk->smart, $disk->wearout, present: false, previous: $before, model: $disk->model);

            $vanished = $disk->is_present;
            $disk->forceFill(['health' => $health, 'health_problems' => $problems, 'is_present' => false, 'missing_since' => $disk->missing_since ?? now()])->save();

            if ($vanished) {
                self::record('node_disk.missing', $disk, $node);
            }

            $this->reportDisk($lines, $before, $disk, $node);
        }
    }

    private static function record(string $action, NodeDisk $disk, Node $node): void
    {
        AuditLog::record($action, null, $node, ['devpath' => $disk->devpath, 'model' => $disk->model, 'serial' => $disk->serial]);
    }

    /** @param  list<array{0: string, 1?: array<string, string|int>}>  $lines */
    private function judgeNetwork(Storage $storage, ?NetworkStorage $share, Node $node, bool $online, bool $occupied, StorageHealthCheck $check, array &$lines): void
    {
        $before = $storage->health;
        $since = null;

        if ($share === null && $storage->unavailable_since !== null) {
            // The definition disappeared. Even an offline node no longer holds the notice open.
            [$health, $problems] = [StorageHealth::Unknown, []];
        } elseif ($share?->disabled || ($share !== null && ! $share->allows($node))) {
            [$health, $problems] = [StorageHealth::Unknown, []];
        } elseif (! $online) {
            return;
        } elseif ($storage->is_available) {
            [$health, $problems] = $check->storage(true, $storage->used_bytes, $storage->total_bytes, previous: $before, inUse: $storage->isInUse());
        } elseif ($share === null) {
            [$health, $problems] = [StorageHealth::Unknown, []];
        } else {
            $since = $storage->unavailable_since ?? now();
            $disks = array_intersect(['images', 'rootdir'], $share->content ?: $storage->content) !== [];
            [$health, $problems] = $check->networkOutage($storage->unavailable_since !== null, $storage->use_for_backups, $occupied && $disks);
        }

        $storage->forceFill([
            'unavailable_since' => $since, 'health' => $health, 'health_problems' => $problems,
            'pool_state' => null, 'metadata_used_bytes' => null, 'metadata_total_bytes' => null,
        ])->save();

        $this->report($lines, $before, $health, $problems, 'Storage :storage on node :node:', [
            'storage' => $storage->name, 'node' => $node->name,
        ]);
    }

    /**
     * What could not be read this time keeps its last known value: the storage
     * configuration, the node's pools, or the Ceph health.
     *
     * @param  array<string, StorageConfig>|null  $configs
     * @param  array{zfs: array<string, ZfsPoolInfo>, thin: array<string, ThinPoolInfo>|null}|null  $pools
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines
     */
    private function judgeStorage(
        Storage $storage,
        ?array $configs,
        ?array $pools,
        ?string $cephHealth,
        StorageHealthCheck $check,
        array &$lines,
        Node $node,
    ): void {
        $poolState = $storage->pool_state;
        $metadataUsed = $storage->metadata_used_bytes;
        $metadataTotal = $storage->metadata_total_bytes;

        if ($configs !== null) {
            $config = $configs[$storage->name] ?? null;
            $zpool = $config?->zpool();
            $thinKey = $config !== null && $config->type === 'lvmthin' && $config->volumeGroup !== null && $config->thinPool !== null
                ? "{$config->volumeGroup}/{$config->thinPool}"
                : null;

            if ($config?->usesManagedCeph()) {
                $poolState = $cephHealth;
            } elseif ($zpool === null) {
                $poolState = null;
            } elseif ($pools !== null) {
                $poolState = ($pools['zfs'][$zpool] ?? null)?->health;
            }

            if ($thinKey === null) {
                $metadataUsed = $metadataTotal = null;
            } elseif (isset($pools['thin'])) {
                $thin = $pools['thin'][$thinKey] ?? null;
                $metadataUsed = $thin?->metadataUsedBytes;
                $metadataTotal = $thin?->metadataTotalBytes;
            }
        }

        $isCeph = $poolState !== null && str_starts_with($poolState, 'HEALTH_');
        $before = $storage->health;

        [$health, $problems] = $check->storage(
            $storage->is_available,
            $storage->used_bytes,
            $storage->total_bytes,
            $isCeph ? null : $poolState,
            $metadataUsed,
            $metadataTotal,
            $isCeph ? $poolState : null,
            previous: $before,
            inUse: $storage->isInUse(),
        );

        $storage->forceFill([
            'unavailable_since' => null,
            'health' => $health,
            'health_problems' => $problems,
            'pool_state' => $poolState,
            'metadata_used_bytes' => $metadataUsed,
            'metadata_total_bytes' => $metadataTotal,
        ])->save();

        $this->report($lines, $before, $health, $problems, 'Storage :storage on node :node:', [
            'storage' => $storage->name,
            'node' => $node->name,
        ]);
    }

    /**
     * Judges a storage again from what the last sync read, after an
     * administrator ticked or unticked it: a storage the panel stops using
     * stops raising its space and availability at once. Mails nothing.
     */
    public function rejudge(Storage $storage): void
    {
        // Only a sync can confirm an outage or judge a node's eligibility.
        if ($storage->isNetworkShare() && (! $storage->is_available || $storage->health === StorageHealth::Unknown)) {
            return;
        }

        $poolState = $storage->pool_state;
        $isCeph = $poolState !== null && str_starts_with($poolState, 'HEALTH_');

        [$health, $problems] = StorageHealthCheck::fromSettings()->storage(
            $storage->is_available,
            $storage->used_bytes,
            $storage->total_bytes,
            $isCeph ? null : $poolState,
            $storage->metadata_used_bytes,
            $storage->metadata_total_bytes,
            $isCeph ? $poolState : null,
            previous: $storage->health,
            inUse: $storage->isInUse(),
        );

        $storage->forceFill(['health' => $health, 'health_problems' => $problems])->save();
    }

    /**
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines
     */
    private function reportDisk(array &$lines, StorageHealth $before, NodeDisk $disk, Node $node): void
    {
        $this->report($lines, $before, $disk->health, $disk->health_problems ?? [], 'Disk :disk (:model) on node :node:', [
            'disk' => $disk->devpath,
            'model' => $disk->model ?? '—',
            'node' => $node->name,
        ]);
    }

    /**
     * Adds the mail lines of something that got worse.
     *
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines
     * @param  list<array{severity: string, message: string, replace: array<string, string|int>}>  $problems
     * @param  array<string, string|int>  $replace
     */
    private function report(array &$lines, StorageHealth $before, StorageHealth $after, array $problems, string $title, array $replace): void
    {
        if (! $after->isWorseThan($before)) {
            return;
        }

        $lines[] = [$title, $replace];

        foreach ($problems as $problem) {
            $lines[] = [$problem['message'], $problem['replace']];
        }
    }
}
