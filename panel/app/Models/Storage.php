<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\StorageHealth;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Proxmox storage as seen from one node (shared storages appear once per node).
 *
 * @phpstan-type HealthProblem array{severity: string, message: string, replace: array<string, string|int>}
 *
 * @property string $reader
 * @property array<string,mixed>|null $reader_config
 * @property int $id
 * @property int $node_id
 * @property string $name
 * @property string $type
 * @property list<string> $content
 * @property bool $is_shared
 * @property bool $is_available
 * @property Carbon|null $unavailable_since
 * @property bool $volume_chains LVM and file storages: snapshots as chains of volumes (docs/adr/0107)
 * @property string|null $datastore pbs: the datastore with its namespace, e.g. main/customers
 * @property bool $use_for_servers
 * @property bool $use_for_backups backups of servers may go here (docs/adr/0051 §4)
 * @property int|null $total_bytes
 * @property int|null $used_bytes
 * @property StorageHealth $health the worst of its problems at the last sync (docs/adr/0047)
 * @property list<HealthProblem>|null $health_problems what is wrong: English keys with their placeholders
 * @property string|null $pool_state the state of its ZFS pool (ONLINE, DEGRADED…) or of the Ceph cluster (HEALTH_OK…)
 * @property int|null $metadata_used_bytes LVM thin pools: metadata in use
 * @property int|null $metadata_total_bytes
 * @property string|null $disk_backing what it lives on: lvm:<vg>, zfs:<pool>, mount:<device>, network (App\Domain\Infrastructure\StorageDisks)
 * @property list<string>|null $disk_devpaths the node's physical disks it lives on
 * @property bool $disk_guessed whether that is a guess (the root file system, a pool of files)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Node $node
 */
#[Fillable(['use_for_servers', 'use_for_backups'])]
class Storage extends Model
{
    use RespectsAccessScope;

    protected $hidden = ['reader_config'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'reader_config' => 'encrypted:array',
            'is_shared' => 'boolean',
            'is_available' => 'boolean',
            'unavailable_since' => 'datetime',
            'volume_chains' => 'boolean',
            'use_for_servers' => 'boolean',
            'use_for_backups' => 'boolean',
            'total_bytes' => 'integer',
            'used_bytes' => 'integer',
            'health' => StorageHealth::class,
            'health_problems' => 'array',
            'metadata_used_bytes' => 'integer',
            'metadata_total_bytes' => 'integer',
            'disk_devpaths' => 'array',
            'disk_guessed' => 'boolean',
        ];
    }

    public function isNetworkShare(): bool
    {
        return in_array($this->type, ['nfs', 'cifs'], true);
    }

    public function supportsVmDisks(): bool
    {
        return in_array('images', $this->content, true);
    }

    /** File storages: their disk images are files Proxmox can copy between them. */
    private const array FILE_TYPES = ['dir', 'nfs', 'cifs', 'glusterfs', 'cephfs'];

    /**
     * Whether its disk images are files (a directory, NFS, CIFS…), whose
     * format Proxmox lets us choose: only qcow2 files take snapshots.
     */
    public function storesImageFiles(): bool
    {
        return in_array($this->type, self::FILE_TYPES, true);
    }

    /**
     * Whether Proxmox takes snapshots of VM disks on it. On file storages and
     * LVM only of qcow2 images, which Proxmox itself checks; LVM only as
     * volume chains (docs/adr/0107).
     */
    public function takesSnapshots(): bool
    {
        return in_array($this->type, ['lvmthin', 'zfspool', 'rbd', 'dir', 'nfs', 'cifs'], true) || $this->chainsVolumes();
    }

    /**
     * Whether only the newest snapshot can be rolled back to: Proxmox refuses
     * an older one on ZFS and on volume chains ("is not most recent snapshot",
     * PVE 9.3.1, 2026-12-28).
     */
    public function rollsBackOnlyToNewest(): bool
    {
        return $this->type === 'zfspool' || ($this->volume_chains && ($this->type === 'lvm' || $this->storesImageFiles()));
    }

    /** LVM without a thin pool, with snapshots as volume chains: every snapshot is a volume as large as the disk. */
    public function chainsVolumes(): bool
    {
        return $this->type === 'lvm' && $this->volume_chains;
    }

    /**
     * The format to ask for when Proxmox writes a whole disk to it, so that
     * the disk can take snapshots; null where there is no choice.
     */
    public function imageFormat(): ?string
    {
        return $this->storesImageFiles() || $this->chainsVolumes() ? 'qcow2' : null;
    }

    /**
     * Whether a disk on it may grow while the VM has snapshots. Proxmox grew
     * disks with snapshots on LVM-thin, ZFS and qcow2 files of a directory
     * storage, and a rollback took the volume and its configuration back to
     * the snapshot's size together (PVE 9.3.1, 2026-12-09; Ceph RBD on
     * 2026-12-23; LVM volume chains on 2026-12-28). File storages hold snapshots only in qcow2 files. Other
     * types are not verified.
     */
    public function growsWithSnapshots(): bool
    {
        return in_array($this->type, ['lvmthin', 'zfspool', 'rbd', ...self::FILE_TYPES], true) || $this->chainsVolumes();
    }

    /** Raw storages: LVM-thin volumes and the raw images of file storages copy into each other. */
    private const array RAW_TYPES = ['lvmthin', ...self::FILE_TYPES];

    /**
     * Whether Proxmox can copy a VM's disks from this storage to $target when
     * it migrates the VM to another node or cluster. A migration copies at
     * least the cloud-init drive offline, and Proxmox copies offline only
     * between storages with a transfer format in common: "cannot migrate from
     * storage type 'lvmthin' to 'zfspool'" and back, also 'dir' to 'zfspool',
     * also for a running VM, while 'dir' and 'lvmthin' copy raw images both
     * ways (PVE 9.3.1, 2026-12-07). Allowed: the same type, or two raw ones
     * (file storages and LVM-thin). The images' format matters too
     * (takesImagesOffline()).
     */
    public function copiesTo(self $target): bool
    {
        return $this->type === $target->type
            || (in_array($this->type, self::RAW_TYPES, true) && in_array($target->type, self::RAW_TYPES, true));
    }

    /** Whether it copies raw images with every other storage that does, not only with its own type. */
    public function copiesRaw(): bool
    {
        return in_array($this->type, self::RAW_TYPES, true);
    }

    /**
     * Whether Proxmox copies images of these formats to this storage offline
     * (a stopped VM, a template copy, a move to another location). Only file
     * storages take images other than raw: "unsupported format 'qcow2' for
     * storage type lvmthin" (PVE 9.3.1, 2026-12-07). A live migration mirrors
     * the disks and converts them, so a running VM's qcow2 disk moved to
     * LVM-thin.
     *
     * @param  list<string>  $formats  ProxmoxTemplate::imageFormatsOf()
     */
    public function takesImagesOffline(array $formats): bool
    {
        return in_array($this->type, self::FILE_TYPES, true) || array_diff($formats, ['raw']) === [];
    }

    /**
     * Whether Proxmox may put backups on it (content type "backup").
     */
    public function supportsBackups(): bool
    {
        return in_array('backup', $this->content, true);
    }

    /**
     * Free room in bytes, or null when Proxmox did not report it.
     */
    public function freeBytes(): ?int
    {
        return $this->total_bytes === null || $this->used_bytes === null ? null : max(0, $this->total_bytes - $this->used_bytes);
    }

    /**
     * Also a node administrators removed (docs/adr/0057), whose storages are
     * kept, unavailable. Queries that want only present nodes say so
     * (withoutTrashed()).
     *
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /**
     * Whether the panel puts server disks or backups on it (docs/adr/0047).
     */
    public function isInUse(): bool
    {
        return $this->use_for_servers || $this->use_for_backups;
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes);
    }
}
