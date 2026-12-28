<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\NodePoolKind;
use App\Enums\StorageHealth;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The last reading of a pool on one node (docs/adr/0102).
 *
 * @phpstan-import-type HealthProblem from Storage
 * @phpstan-import-type Vdev from \App\Proxmox\Data\ZfsPoolDetails
 *
 * @property int $id
 * @property int $node_id
 * @property NodePoolKind $kind
 * @property string $name
 * @property string $volume_group
 * @property int|null $size_bytes
 * @property int|null $used_bytes
 * @property int|null $metadata_size_bytes
 * @property int|null $metadata_used_bytes
 * @property list<string> $devices
 * @property array{state?: string|null, volumes?: int|null, path?: string, filesystem?: string|null, frag?: int|null, dedup?: float|null, scan?: string|null, errors?: string|null, stale?: bool, vdevs?: list<Vdev>, first_fault?: string|null, faults?: int, datasets?: array<string, string>} $details
 * @property list<string>|null $storages null until the storage configuration could be read
 * @property StorageHealth $health
 * @property list<HealthProblem>|null $health_problems
 * @property bool $is_present
 * @property Carbon|null $missing_since
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Node $node
 */
class NodePool extends Model
{
    use RespectsAccessScope;

    /** @return array{kind: string, name: string, volume_group: string} */
    public function identity(): array
    {
        return ['kind' => $this->kind->value, 'name' => $this->name, 'volume_group' => $this->volume_group];
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            ...$this->identity(),
            'size_bytes' => $this->size_bytes,
            'used_bytes' => $this->used_bytes,
            'metadata_size_bytes' => $this->metadata_size_bytes,
            'metadata_used_bytes' => $this->metadata_used_bytes,
            'devices' => $this->devices,
            'details' => (object) $this->details,
            'storages' => $this->storages,
            'health' => $this->health->value,
            'health_problems' => $this->health_problems ?? [],
            'is_present' => $this->is_present,
            'missing_since' => $this->missing_since?->toIso8601String(),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => NodePoolKind::class,
            'size_bytes' => 'integer',
            'used_bytes' => 'integer',
            'metadata_size_bytes' => 'integer',
            'metadata_used_bytes' => 'integer',
            'devices' => 'array',
            'details' => 'array',
            'storages' => 'array',
            'health' => StorageHealth::class,
            'health_problems' => 'array',
            'is_present' => 'boolean',
            'missing_since' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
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
