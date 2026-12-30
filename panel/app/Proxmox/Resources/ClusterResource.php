<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\BackupJobConfig;
use App\Proxmox\Data\CephDetails;
use App\Proxmox\Data\CephStatus;
use App\Proxmox\Data\ClusterStatus;
use App\Proxmox\Data\ClusterTask;
use App\Proxmox\Data\DatacenterFirewall;
use App\Proxmox\Data\StorageConfig;
use App\Proxmox\Data\StorageInfo;
use App\Proxmox\Data\VmResource;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;

final readonly class ClusterResource
{
    /**
     * @param  string|null  $resourcePool  the cluster's resource pool: guests outside it
     *                                     (templates aside) are never listed (docs/adr/0071)
     */
    public function __construct(private ProxmoxClient $client, private ?string $resourcePool = null) {}

    public function status(): ClusterStatus
    {
        return ClusterStatus::fromEntries(self::listOfArrays($this->client->get('/cluster/status')));
    }

    /** @return list<array<string, mixed>> */
    public function haStatus(): array
    {
        return $this->haEntries('/cluster/ha/status/current');
    }

    /** @return list<array<string, mixed>> */
    public function haResources(): array
    {
        return $this->haEntries('/cluster/ha/resources');
    }

    /** @return list<array<string, mixed>> */
    private function haEntries(string $path): array
    {
        $data = $this->client->get($path);

        if (! is_array($data) || ! array_is_list($data) || count(self::listOfArrays($data)) !== count($data)) {
            throw new ProxmoxException('Invalid Proxmox HA response.');
        }

        return self::listOfArrays($data);
    }

    /**
     * @return list<StorageInfo>
     */
    public function storages(): array
    {
        return array_map(
            StorageInfo::fromArray(...),
            self::listOfArrays($this->client->get('/cluster/resources', ['type' => 'storage'])),
        );
    }

    /**
     * The storage configuration (storage.cfg): which pool or volume group each storage uses.
     *
     * @return list<StorageConfig>
     */
    public function storageConfigs(): array
    {
        $data = $this->client->get('/storage');
        if (! is_array($data) || ! array_is_list($data)) {
            throw new ProxmoxException('Invalid Proxmox storage list.');
        }

        $configs = [];
        foreach ($data as $row) {
            if (! is_array($row) || ! is_string($row['storage'] ?? null) || ! is_string($row['type'] ?? null)) {
                throw new ProxmoxException('Invalid Proxmox storage entry.');
            }
            $configs[] = StorageConfig::fromArray($row);
        }

        return $configs;
    }

    /**
     * The health of the Ceph cluster Proxmox manages (fails where Ceph is not set up).
     */
    public function cephStatus(): CephStatus
    {
        return CephStatus::fromArray((array) $this->client->get('/cluster/ceph/status'));
    }

    /**
     * The flags set on the Ceph cluster, e.g. noout (docs/adr/0106).
     *
     * @return list<string>
     */
    public function cephFlags(): array
    {
        return CephDetails::flags($this->client->get('/cluster/ceph/flags'));
    }

    /**
     * The guests of the cluster's resource pool and the templates the token may
     * read; with no resource pool, every guest (docs/adr/0071 §1). A guest
     * outside the pool is never listed, counted or matched, even when the token
     * can read it.
     *
     * @return list<VmResource>
     */
    public function guests(): array
    {
        $guests = array_map(
            VmResource::fromArray(...),
            self::listOfArrays($this->client->get('/cluster/resources', ['type' => 'vm'])),
        );

        if ($this->resourcePool === null) {
            return $guests;
        }

        return array_values(array_filter(
            $guests,
            fn (VmResource $guest) => $guest->template || $guest->pool === $this->resourcePool,
        ));
    }

    /**
     * The cluster's recent tasks, newest first; only those the token may see
     * (Sys.Audit), less those of guests outside the resource pool (docs/adr/0071
     * §1). Tasks without a guest (node tasks) are kept.
     *
     * @param  list<VmResource>|null  $guests  guests() when the caller read them already
     * @return list<ClusterTask>
     */
    public function tasks(?array $guests = null): array
    {
        $tasks = array_map(
            ClusterTask::fromArray(...),
            self::listOfArrays($this->client->get('/cluster/tasks')),
        );

        if ($this->resourcePool === null) {
            return $tasks;
        }

        $visible = array_flip(array_map(fn (VmResource $guest) => $guest->vmid, $guests ?? $this->guests()));

        return array_values(array_filter(
            $tasks,
            fn (ClusterTask $task) => ! self::namesGuest($task) || isset($visible[(int) $task->id]),
        ));
    }

    /** Whether a task's id is a VMID (guest tasks: qmstart, vzdump of one guest, …). */
    private static function namesGuest(ClusterTask $task): bool
    {
        return $task->id !== null && ctype_digit($task->id);
    }

    /**
     * The datacenter firewall's options (cluster.fw; standalone nodes have one too).
     */
    public function firewall(): DatacenterFirewall
    {
        return DatacenterFirewall::fromArray((array) $this->client->get('/cluster/firewall/options'));
    }

    /**
     * The backup jobs of Datacenter > Backup (docs/adr/0111).
     *
     * @return list<BackupJobConfig>
     */
    public function backupJobs(): array
    {
        $jobs = $this->client->get('/cluster/backup');
        if (! is_array($jobs) || ! array_is_list($jobs) || count(self::listOfArrays($jobs)) !== count($jobs)) {
            throw new ProxmoxException('Invalid Proxmox backup job list.');
        }

        return array_values(array_map(BackupJobConfig::fromArray(...), array_filter(
            self::listOfArrays($jobs),
            fn (array $job): bool => is_string($job['id'] ?? null) && $job['id'] !== '' && ($job['type'] ?? 'vzdump') === 'vzdump',
        )));
    }

    /**
     * The guests a backup job covers, as far as the token may see them.
     *
     * @return list<int>
     */
    public function backupJobGuests(string $job): array
    {
        $data = $this->client->get('/cluster/backup/'.rawurlencode($job).'/included_volumes');
        $guests = is_array($data) ? $data['children'] ?? null : null;
        $ids = array_filter(array_column(self::listOfArrays($guests), 'id'), is_numeric(...));

        // Read as "covers nothing", an unreadable answer would delete the job and its history.
        if (! is_array($guests) || count($ids) !== count($guests)) {
            throw new ProxmoxException('Invalid Proxmox backup job.');
        }

        return array_values(array_map(intval(...), $ids));
    }

    public function nextVmid(): int
    {
        $data = $this->client->get('/cluster/nextid');

        return is_numeric($data) ? (int) $data : 0;
    }

    /**
     * Whether no guest on the cluster uses this VMID. Proxmox answers 400
     * ("VM … already exists") for taken IDs.
     */
    public function isVmidFree(int $vmid): bool
    {
        try {
            $this->client->get('/cluster/nextid', ['vmid' => $vmid]);

            return true;
        } catch (ProxmoxRequestFailed $e) {
            if ($e->status === 400) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Whether a failed request about a guest means that it does not exist on
     * the node it was asked on. Proxmox checks permissions before it looks for
     * the guest: a token with rights on its resource pool only (docs/adr/0071)
     * gets 403 for a VMID nobody uses as well as for a guest outside the pool,
     * and only the free VMIDs tell the two apart (PVE 9.3.1, 2026-12-22).
     *
     * @throws ProxmoxException when the guest exists but the token may not see it
     */
    public function isMissingGuest(int $vmid, ProxmoxRequestFailed $e): bool
    {
        if ($e->status === 500) {
            return str_contains($e->getMessage(), 'does not exist');
        }

        if ($e->status !== 403 || ! str_contains($e->getMessage(), "/vms/{$vmid}, VM.Audit")) {
            return false;
        }

        if ($this->isVmidFree($vmid)) {
            return true;
        }

        $pool = $this->resourcePool ?? '-';

        throw new ProxmoxRequestFailed("VM {$vmid} is not in the resource pool {$pool}, so the panel left it alone. Put it back into the pool on Proxmox if it is this server's.", 403);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listOfArrays(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($data, is_array(...)));
    }
}
