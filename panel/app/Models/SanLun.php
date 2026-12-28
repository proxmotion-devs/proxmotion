<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\StorageHealth;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How one node reaches a LUN, by the last reading (docs/adr/0105).
 *
 * @phpstan-import-type HealthProblem from Storage
 * @phpstan-import-type SanPath from \App\Proxmox\Data\SanLunInfo
 *
 * @property int $id
 * @property int $node_id
 * @property string $wwid
 * @property string|null $devpath null while the node was never seen to reach it
 * @property string|null $transport
 * @property string|null $vendor
 * @property string|null $model
 * @property string|null $serial
 * @property int|null $size_bytes
 * @property string|null $alias
 * @property string|null $multipath
 * @property string|null $usage
 * @property bool $in_use
 * @property string|null $detail
 * @property string|null $volume_group
 * @property string|null $storage
 * @property string|null $target
 * @property int|null $unit
 * @property int|null $paths_active
 * @property int|null $paths_expected
 * @property int|null $paths_total
 * @property list<SanPath> $paths
 * @property string|null $state
 * @property string|null $expected_by the shared storage that needs it on this node, while the node does not see it
 * @property StorageHealth $health
 * @property list<HealthProblem>|null $health_problems
 * @property bool $is_present
 * @property Carbon|null $missing_since
 * @property-read Node $node
 */
class SanLun extends Model
{
    use RespectsAccessScope;

    protected $attributes = ['paths' => '[]', 'health' => 'unknown'];

    public function label(): string
    {
        return $this->alias ?? $this->wwid;
    }

    /** How many paths there should be, as far as anything says so. */
    public function wantedPaths(): ?int
    {
        return $this->paths_expected ?? $this->paths_total;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'in_use' => 'boolean',
            'unit' => 'integer',
            'paths_active' => 'integer',
            'paths_expected' => 'integer',
            'paths_total' => 'integer',
            'paths' => 'array',
            'health' => StorageHealth::class,
            'health_problems' => 'array',
            'is_present' => 'boolean',
            'missing_since' => 'datetime',
        ];
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /** @param  Builder<static>  $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes);
    }
}
