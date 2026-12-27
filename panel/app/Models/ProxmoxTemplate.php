<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A VM template that exists on a cluster. Read-only: maintained by the cluster sync.
 *
 * @property int $id
 * @property int $cluster_id
 * @property int $node_id
 * @property int $vmid
 * @property string|null $name
 * @property list<string>|null $disk_storages the storages its disks are on, null until the sync read its configuration
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Cluster $cluster
 * @property-read Node $node
 * @property int|null $os_templates_count
 */
class ProxmoxTemplate extends Model
{
    use RespectsAccessScope;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vmid' => 'integer',
            'disk_storages' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        // A removed node is soft-deleted (docs/adr/0057); its templates are deleted with it,
        // but one read in between must still find it.
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /**
     * Whether a server's disk on $storage of $node can be cloned from this
     * template: on the template's own node always; on another node of its
     * cluster only from a template on shared storage onto shared storage.
     * Proxmox refuses a clone to another node's local storage ("can't clone
     * to non-shared storage", PVE 9.3.1, 2026-12-06) and any clone to another
     * node of a template on local storage, also onto shared storage ("can't
     * clone VM to node … (VM uses local storage)", PVE 9.3.1, 2026-12-07).
     */
    public function clonableTo(Node $node, Storage $storage): bool
    {
        return $this->node_id === $node->id
            || ($this->cluster_id === $node->cluster_id && $storage->is_shared && $this->onSharedStorage());
    }

    /**
     * Whether every storage its disks are on is shared, so Proxmox clones it
     * to other nodes. True while the sync has not read them (Proxmox then
     * decides, and refuses with its own message).
     */
    public function onSharedStorage(): bool
    {
        if ($this->node->trashed()) {
            return false;
        }

        foreach ($this->disk_storages ?? [] as $name) {
            if ($this->node->storages->firstWhere('name', $name)?->is_shared !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * The storages of a VM configuration's disks and cloud-init drive (not
     * ISO images or empty drives), in the order Proxmox lists them.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function diskStoragesOf(array $config): array
    {
        $storages = [];

        foreach (self::diskVolumesOf($config) as $value) {
            $name = strstr($value, ':', true);

            if ($name !== false && $name !== '') {
                $storages[$name] = true;
            }
        }

        return array_keys($storages);
    }

    /**
     * The image formats of a VM configuration's disks and cloud-init drive:
     * a `format=` option, else the file's extension (qcow2, vmdk, raw);
     * volumes of block storages have none and are raw.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function imageFormatsOf(array $config): array
    {
        $formats = [];

        foreach (self::diskVolumesOf($config) as $value) {
            $options = explode(',', $value);
            $format = 'raw';

            foreach (array_slice($options, 1) as $option) {
                if (str_starts_with($option, 'format=')) {
                    $format = substr($option, 7);
                }
            }

            if ($format === 'raw' && preg_match('/\.(qcow2|vmdk)$/', $options[0], $match) === 1) {
                $format = $match[1];
            }

            $formats[$format] = true;
        }

        return array_map(strval(...), array_keys($formats));
    }

    /**
     * The settings of a VM configuration's disks and cloud-init drive (not
     * ISO images or empty drives).
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function diskVolumesOf(array $config): array
    {
        $volumes = [];

        foreach ($config as $key => $value) {
            if (! is_string($value) || preg_match('/^(scsi|virtio|sata|ide|efidisk|tpmstate)\d+$/', (string) $key) !== 1) {
                continue;
            }

            if (str_contains($value, 'media=cdrom') && ! str_contains($value, 'cloudinit')) {
                continue;
            }

            $volumes[] = $value;
        }

        return $volumes;
    }

    /**
     * Whether a copy of this template may go to $target (Storage::copiesTo()
     * from each storage its disks are on); true while they are unknown, when
     * TemplateCopier reads the configuration itself.
     */
    public function copiesTo(Storage $target): bool
    {
        if ($this->node->trashed()) {
            return false;
        }

        foreach ($this->disk_storages ?? [] as $name) {
            $source = $this->node->storages->firstWhere('name', $name);

            if ($source instanceof Storage && ! $source->copiesTo($target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return BelongsToMany<OsTemplate, $this>
     */
    public function osTemplates(): BelongsToMany
    {
        return $this->belongsToMany(OsTemplate::class);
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
