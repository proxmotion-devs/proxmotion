<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\BackupVolume;
use App\Proxmox\Data\BridgeInfo;
use App\Proxmox\Data\CephDetails;
use App\Proxmox\Data\ClusterTask;
use App\Proxmox\Data\DirectoryMount;
use App\Proxmox\Data\DiskInfo;
use App\Proxmox\Data\DiskSmart;
use App\Proxmox\Data\NodeCertificate;
use App\Proxmox\Data\NodeInfo;
use App\Proxmox\Data\NodePackage;
use App\Proxmox\Data\NodeRepositories;
use App\Proxmox\Data\NodeRrdPoint;
use App\Proxmox\Data\NodeStatus;
use App\Proxmox\Data\NodeSystem;
use App\Proxmox\Data\ReplicationStatus;
use App\Proxmox\Data\SanLunInfo;
use App\Proxmox\Data\SanSessionInfo;
use App\Proxmox\Data\ThinPoolInfo;
use App\Proxmox\Data\Upid;
use App\Proxmox\Data\VolumeGroupInfo;
use App\Proxmox\Data\ZfsPoolDetails;
use App\Proxmox\Data\ZfsPoolInfo;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClient;

final readonly class NodesResource
{
    public function __construct(private ProxmoxClient $client) {}

    /**
     * @return list<NodeInfo>
     */
    public function list(): array
    {
        return array_map(
            NodeInfo::fromArray(...),
            ClusterResource::listOfArrays($this->client->get('/nodes')),
        );
    }

    /**
     * @return list<BridgeInfo>
     */
    public function bridges(string $node): array
    {
        return array_map(
            BridgeInfo::fromArray(...),
            ClusterResource::listOfArrays(
                $this->client->get('/nodes/'.rawurlencode($node).'/network', ['type' => 'any_bridge']),
            ),
        );
    }

    /**
     * What the node is doing right now: CPU, I/O wait, load, memory, KSM (Sys.Audit on the node).
     */
    public function status(string $node): NodeStatus
    {
        return NodeStatus::fromArray((array) $this->client->get('/nodes/'.rawurlencode($node).'/status'));
    }

    /** Its versions, how it was started and its processor (Sys.Audit on the node, docs/adr/0098). */
    public function system(string $node): NodeSystem
    {
        return NodeSystem::fromArray((array) $this->client->get('/nodes/'.rawurlencode($node).'/status'));
    }

    /**
     * The Proxmox packages of the node and its installed kernels (Sys.Audit on the node).
     *
     * @return list<NodePackage>
     */
    public function packages(string $node): array
    {
        return array_map(
            NodePackage::fromArray(...),
            ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/apt/versions')),
        );
    }

    /**
     * The updates the node's package lists offered at their last refresh (Sys.Audit on the node).
     * Reading them never refreshes the lists or installs anything.
     *
     * @return list<array{name: string, title: string|null, from: string|null, to: string|null, origin: string|null}>
     */
    public function pendingUpdates(string $node): array
    {
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? mb_substr($value, 0, 200) : null;

        return array_map(fn (array $package): array => [
            'name' => (string) $text($package['Package'] ?? null),
            'title' => $text($package['Title'] ?? null),
            // Missing for a package an update adds, such as a new kernel.
            'from' => $text($package['OldVersion'] ?? null),
            'to' => $text($package['Version'] ?? null),
            'origin' => $text($package['Origin'] ?? null),
        ], ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/apt/update')));
    }

    /** Where the node gets its packages from (Sys.Audit on the node). */
    public function repositories(string $node): NodeRepositories
    {
        return NodeRepositories::fromArray((array) $this->client->get('/nodes/'.rawurlencode($node).'/apt/repositories'));
    }

    /**
     * The node's latest refreshes of its package lists, newest first: when each
     * ended and whether it worked.
     *
     * @return list<array{ended: int, succeeded: bool}>
     */
    public function packageRefreshes(string $node): array
    {
        $tasks = ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/tasks', ['typefilter' => 'aptupdate', 'limit' => 20]));
        $ended = array_values(array_filter($tasks, fn (array $task): bool => ($task['type'] ?? null) === 'aptupdate' && is_numeric($task['endtime'] ?? null)));

        return array_map(fn (array $task): array => [
            'ended' => (int) $task['endtime'],
            'succeeded' => ($task['status'] ?? null) === 'OK' || str_starts_with((string) ($task['status'] ?? ''), 'WARNINGS'),
        ], $ended);
    }

    /**
     * The node's certificates with their PEM (Sys.Audit on the node).
     *
     * @return list<NodeCertificate>
     */
    public function certificates(string $node): array
    {
        return array_map(
            NodeCertificate::fromArray(...),
            ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/certificates/info')),
        );
    }

    /**
     * The node's history from Proxmox's round-robin database (Sys.Audit on the node).
     *
     * @param  'hour'|'day'|'week'|'month'|'year'  $timeframe
     * @return list<NodeRrdPoint>
     */
    public function rrd(string $node, string $timeframe): array
    {
        return array_map(
            NodeRrdPoint::fromArray(...),
            ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/rrddata', ['timeframe' => $timeframe, 'cf' => 'AVERAGE'])),
        );
    }

    /**
     * Ceph as one node of its cluster reports it (docs/adr/0106).
     *
     * @param  'osd'|'pool'|'mon'|'mgr'|'mds'|'fs'  $part
     * @return list<array<string, mixed>>
     */
    public function ceph(string $node, string $part): array
    {
        $data = $this->client->get('/nodes/'.rawurlencode($node).'/ceph/'.$part);
        if (! is_array($data)) {
            throw new ProxmoxException('Invalid Ceph answer.');
        }

        return match ($part) {
            'osd' => CephDetails::osds($data),
            'pool' => CephDetails::pools($data),
            'fs' => CephDetails::fileSystems($data),
            default => CephDetails::daemons($part, $data),
        };
    }

    /** @return list<SanLunInfo> */
    public function sanLuns(string $node): array
    {
        return array_map(SanLunInfo::fromArray(...), $this->sanRows($node, 'luns'));
    }

    /** @return list<SanSessionInfo> */
    public function sanSessions(string $node): array
    {
        return array_map(SanSessionInfo::fromArray(...), $this->sanRows($node, 'iscsi/target'));
    }

    /** @return list<array<string, mixed>> */
    private function sanRows(string $node, string $endpoint): array
    {
        $data = $this->client->get('/nodes/'.rawurlencode($node).'/san/'.$endpoint);
        if (! is_array($data) || ! array_is_list($data) || count($data) > 4096) {
            throw new ProxmoxException('Invalid SAN inventory.');
        }

        $rows = ClusterResource::listOfArrays($data);
        if (count($rows) !== count($data)) {
            throw new ProxmoxException('Incomplete SAN inventory.');
        }

        return $rows;
    }

    /**
     * The node's physical disks with their SMART result (Sys.Audit on the node).
     *
     * @return list<DiskInfo>
     */
    public function disks(string $node): array
    {
        return array_map(
            DiskInfo::fromArray(...),
            ClusterResource::listOfArrays($this->client->get('/nodes/'.rawurlencode($node).'/disks/list')),
        );
    }

    /**
     * One disk's SMART data: its result and temperature (Sys.Audit on the node).
     * Proxmox runs smartctl for it, so it is asked for sparingly (docs/adr/0059 §2).
     */
    public function smart(string $node, string $disk): DiskSmart
    {
        return DiskSmart::fromArray((array) $this->client->get('/nodes/'.rawurlencode($node).'/disks/smart', ['disk' => $disk]));
    }

    /**
     * The node's LVM volume groups with the devices of their physical volumes.
     *
     * @return list<VolumeGroupInfo>
     */
    public function volumeGroups(string $node): array
    {
        $tree = $this->client->get('/nodes/'.rawurlencode($node).'/disks/lvm');

        return array_map(VolumeGroupInfo::fromArray(...), self::poolRows(is_array($tree) ? ($tree['children'] ?? null) : null));
    }

    public function zfsPoolDetails(string $node, string $pool): ZfsPoolDetails
    {
        $tree = $this->client->get('/nodes/'.rawurlencode($node).'/disks/zfs/'.rawurlencode($pool));

        return ZfsPoolDetails::fromArray($tree);
    }

    /**
     * The directories Proxmox mounted for directory storages, with their device.
     *
     * @return list<DirectoryMount>
     */
    public function directoryMounts(string $node): array
    {
        return array_map(
            DirectoryMount::fromArray(...),
            self::poolRows($this->client->get('/nodes/'.rawurlencode($node).'/disks/directory')),
        );
    }

    /**
     * A broken list must never mark all the node's pools missing.
     *
     * @return list<array<string, mixed>>
     */
    private static function poolRows(mixed $data): array
    {
        $rows = ClusterResource::listOfArrays($data);
        if (! is_array($data) || ! array_is_list($data) || count($rows) !== count($data)) {
            throw new ProxmoxException('Incomplete storage pool list.');
        }

        return $rows;
    }

    /**
     * @return list<ZfsPoolInfo>
     */
    public function zfsPools(string $node): array
    {
        $pools = [];
        foreach (self::poolRows($this->client->get('/nodes/'.rawurlencode($node).'/disks/zfs')) as $row) {
            $pool = ZfsPoolInfo::fromArray($row);
            if ($pool->name === '' || in_array($pool->name, ['.', '..'], true) || isset($pools[$pool->name])) {
                throw new ProxmoxException('Incomplete ZFS pool identity.');
            }
            $pools[$pool->name] = $pool;
        }

        return array_values($pools);
    }

    /**
     * @return list<ThinPoolInfo>
     */
    public function thinPools(string $node): array
    {
        return array_map(
            ThinPoolInfo::fromArray(...),
            self::poolRows($this->client->get('/nodes/'.rawurlencode($node).'/disks/lvmthin')),
        );
    }

    /**
     * Back up one VM to a storage (docs/adr/0051 §4): in snapshot mode, so
     * it keeps running (the guest agent freezes its file systems), and
     * without pruning, which the panel does itself. Proxmox Backup Server
     * compresses on its own and takes no compress option.
     */
    public function vzdump(string $node, int $vmid, string $storage, bool $compress, string $notes): Upid
    {
        $params = [
            'vmid' => $vmid,
            'storage' => $storage,
            'mode' => 'snapshot',
            'remove' => 0,
            'notes-template' => $notes,
        ];

        if ($compress) {
            $params['compress'] = 'zstd';
        }

        $result = $this->client->post('/nodes/'.rawurlencode($node).'/vzdump', $params);

        return Upid::parse(is_string($result) ? $result : '');
    }

    /**
     * The replication jobs whose source is the node, with their state (docs/adr/0111).
     *
     * @return list<ReplicationStatus>
     */
    public function replications(string $node): array
    {
        $jobs = $this->client->get('/nodes/'.rawurlencode($node).'/replication');
        if (! is_array($jobs)) {
            throw new ProxmoxException('Invalid Proxmox replication list.');
        }

        return array_values(array_map(ReplicationStatus::fromArray(...), array_filter(
            ClusterResource::listOfArrays($jobs),
            fn (array $job): bool => is_string($job['id'] ?? null) && ($job['source'] ?? $node) === $node,
        )));
    }

    /**
     * The vzdump tasks the node's own scheduler started, newest first, running ones included.
     * Backups the panel takes run as its token.
     *
     * @return list<ClusterTask>
     */
    public function scheduledBackupTasks(string $node, int $since): array
    {
        $tasks = $this->client->get('/nodes/'.rawurlencode($node).'/tasks', [
            'typefilter' => 'vzdump', 'userfilter' => 'root@pam', 'source' => 'all', 'since' => $since, 'limit' => 500,
        ]);
        if (! is_array($tasks)) {
            throw new ProxmoxException('Invalid Proxmox task list.');
        }

        return array_values(array_filter(
            array_map(
                // Here Proxmox calls a task that has not ended RUNNING.
                fn (array $task): ClusterTask => ClusterTask::fromArray(empty($task['endtime']) && ($task['status'] ?? null) === 'RUNNING' ? [...$task, 'status' => null] : $task),
                ClusterResource::listOfArrays($tasks),
            ),
            fn (ClusterTask $task): bool => $task->type === 'vzdump' && $task->user === 'root@pam' && $task->upid !== '',
        ));
    }

    /**
     * The backups on a storage the token may see, of one VM or of all.
     *
     * @return list<BackupVolume>
     */
    public function backups(string $node, string $storage, ?int $vmid = null): array
    {
        $volumes = $this->client->get(
            '/nodes/'.rawurlencode($node).'/storage/'.rawurlencode($storage).'/content',
            ['content' => 'backup', ...($vmid === null ? [] : ['vmid' => $vmid])],
        );

        // A backup that is not listed counts as deleted: only a list that can be read says so.
        if (! is_array($volumes) || ! array_is_list($volumes)) {
            throw new ProxmoxException('Invalid Proxmox backup list.');
        }

        return array_map(function (mixed $volume): BackupVolume {
            if (! is_array($volume) || ! is_string($volume['volid'] ?? null)) {
                throw new ProxmoxException('Invalid Proxmox backup list.');
            }

            /** @var array<string, mixed> $volume */
            return BackupVolume::fromArray($volume);
        }, $volumes);
    }

    public function hasContainerArchive(string $node, string $volume): bool
    {
        $storage = explode(':', $volume, 2)[0];

        return in_array($volume, $this->containerArchives($node, $storage), true);
    }

    /** @return list<string> */
    public function containerArchives(string $node, string $storage): array
    {
        $entries = $this->client->get(
            '/nodes/'.rawurlencode($node).'/storage/'.rawurlencode($storage).'/content',
            ['content' => 'vztmpl'],
        );

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new ProxmoxException('Proxmox returned an invalid LXC archive list.');
        }

        $volumes = [];
        foreach ($entries as $entry) {
            $volume = is_array($entry) ? ($entry['volid'] ?? null) : null;
            if (! is_string($volume) || strlen($volume) > 255 || ! str_starts_with($volume, $storage.':vztmpl/')) {
                throw new ProxmoxException('Proxmox returned an invalid LXC archive volume.');
            }
            $volumes[] = $volume;
        }

        return $volumes;
    }

    /**
     * The volume ids a storage holds for a VM (any content).
     *
     * @return list<string>
     */
    public function volumes(string $node, string $storage, ?int $vmid = null): array
    {
        return array_values(array_filter(array_map(
            fn (array $entry) => is_string($entry['volid'] ?? null) ? $entry['volid'] : null,
            ClusterResource::listOfArrays($this->client->get(
                '/nodes/'.rawurlencode($node).'/storage/'.rawurlencode($storage).'/content',
                $vmid === null ? [] : ['vmid' => $vmid],
            )),
        )));
    }

    /**
     * Delete a volume from a storage; recent Proxmox versions answer with a task.
     */
    public function deleteVolume(string $node, string $storage, string $volume): ?Upid
    {
        $result = $this->client->delete('/nodes/'.rawurlencode($node).'/storage/'.rawurlencode($storage).'/content/'.rawurlencode($volume));

        return is_string($result) && str_starts_with($result, 'UPID:') ? Upid::parse($result) : null;
    }
}
