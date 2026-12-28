<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The Ceph cluster Proxmox manages on a cluster, as the last syncs read it (docs/adr/0106).
 *
 * @property int $id
 * @property int $cluster_id
 * @property string|null $fsid
 * @property list<string> $check_codes
 * @property bool $has_manager
 * @property array<string, mixed> $figures
 * @property list<string> $flags
 * @property list<array<string, mixed>> $daemons
 * @property list<array<string, mixed>> $file_systems
 * @property list<array<string, mixed>> $osds
 * @property list<array<string, mixed>> $pools
 * @property Carbon|null $status_read_at
 * @property Carbon|null $services_read_at
 * @property Carbon|null $usage_read_at
 * @property-read Cluster $cluster
 */
class CephCluster extends Model
{
    use RespectsAccessScope;

    protected $attributes = [
        'check_codes' => '[]', 'figures' => '[]', 'flags' => '[]', 'daemons' => '[]',
        'file_systems' => '[]', 'osds' => '[]', 'pools' => '[]',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'check_codes' => 'array', 'has_manager' => 'boolean', 'figures' => 'array', 'flags' => 'array',
            'daemons' => 'array', 'file_systems' => 'array', 'osds' => 'array', 'pools' => 'array',
            'status_read_at' => 'datetime', 'services_read_at' => 'datetime', 'usage_read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Cluster, $this> */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /** @param  Builder<static>  $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('cluster_id'), $scope->clusters);
    }
}
