<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\ClusterType;
use App\Enums\NodeStatus;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Database\Factories\NodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A Proxmox node. Created and updated by the cluster sync; admins only
 * change the placement settings (maintenance, over-commit, limits). A node
 * Proxmox no longer reports can be removed by an administrator: it is
 * soft-deleted, since terminated servers and past moves keep pointing at it,
 * and restored by the sync when Proxmox reports it again (docs/adr/0057).
 *
 * @property int $id
 * @property string $uuid
 * @property int $cluster_id
 * @property string $name
 * @property string|null $address its address in /cluster/status, from the sync
 * @property string|null $api_host where its API answers, set by an administrator; overrides $address (docs/adr/0037 §5)
 * @property NodeStatus $status
 * @property bool $is_maintenance
 * @property bool $lxc_provisioning_enabled
 * @property int|null $cpu_cores
 * @property int|null $memory_bytes
 * @property string $cpu_overcommit
 * @property string $memory_overcommit
 * @property string $disk_overcommit
 * @property int|null $max_servers
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $bridges_read_at when the sync last read its network bridges
 * @property Carbon|null $pools_read_at last complete pool inventory (docs/adr/0102)
 * @property string|null $disk_health_error why its disks and pools could not be read at the last sync (docs/adr/0047)
 * @property Carbon|null $san_read_at the last reading of its SAN storage (docs/adr/0105)
 * @property array<string, mixed>|null $system what it runs and how it was started, from the sync (docs/adr/0098)
 * @property Carbon|null $system_read_at
 * @property string|null $system_error why that could not be read at the last sync
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at when an administrator removed it from the panel
 * @property-read Cluster $cluster
 */
#[Fillable(['is_maintenance', 'lxc_provisioning_enabled', 'cpu_overcommit', 'memory_overcommit', 'disk_overcommit', 'max_servers', 'api_host'])]
class Node extends Model
{
    /** @use HasFactory<NodeFactory> */
    use HasFactory, HasPublicUuid, SoftDeletes;

    use RespectsAccessScope;

    /** @var array<string, mixed> */
    protected $attributes = [
        'lxc_provisioning_enabled' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => NodeStatus::class,
            'is_maintenance' => 'boolean',
            'lxc_provisioning_enabled' => 'boolean',
            'cpu_cores' => 'integer',
            'memory_bytes' => 'integer',
            'cpu_overcommit' => 'decimal:2',
            'memory_overcommit' => 'decimal:2',
            'disk_overcommit' => 'decimal:2',
            'max_servers' => 'integer',
            'last_seen_at' => 'datetime',
            'bridges_read_at' => 'datetime',
            'system' => 'array',
            'san_read_at' => 'datetime',
            'pools_read_at' => 'datetime',
            'system_read_at' => 'datetime',
        ];
    }

    /**
     * Where its API answers: what an administrator set, else its address in
     * the cluster, else the cluster's first host for a standalone node. A
     * server moved in from another cluster lands on the node behind this
     * address (docs/adr/0037 §5).
     */
    public function apiHost(): ?string
    {
        $host = $this->api_host ?? $this->address;

        if ($host === null && $this->cluster->type === ClusterType::Standalone) {
            return $this->cluster->hosts[0] ?? null;
        }

        return $host;
    }

    /**
     * Whether an administrator may remove it from the panel: offline, or no longer
     * reported by Proxmox (docs/adr/0057).
     */
    public function isRemovable(): bool
    {
        return $this->status !== NodeStatus::Online;
    }

    /**
     * Its packages and pending updates (docs/adr/0099).
     *
     * @return HasOne<NodePackageReport, $this>
     */
    public function packageReport(): HasOne
    {
        return $this->hasOne(NodePackageReport::class);
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class)->withTrashed();
    }

    /**
     * @return HasMany<Storage, $this>
     */
    public function storages(): HasMany
    {
        return $this->hasMany(Storage::class);
    }

    /** @return HasMany<NodePool, $this> */
    public function pools(): HasMany
    {
        return $this->hasMany(NodePool::class);
    }

    /**
     * @return HasMany<NodeDisk, $this>
     */
    public function disks(): HasMany
    {
        return $this->hasMany(NodeDisk::class);
    }

    /**
     * @return HasMany<NetworkBridge, $this>
     */
    public function bridges(): HasMany
    {
        return $this->hasMany(NetworkBridge::class);
    }

    /**
     * @return HasMany<Server, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /**
     * @return BelongsToMany<PlacementGroup, $this>
     */
    public function placementGroups(): BelongsToMany
    {
        return $this->belongsToMany(PlacementGroup::class);
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('id'), $scope->nodes);
    }
}
