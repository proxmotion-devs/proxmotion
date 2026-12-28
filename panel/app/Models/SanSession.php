<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An iSCSI portal of a target as one node sees it (docs/adr/0105).
 *
 * @property int $id
 * @property int $node_id
 * @property string $target
 * @property string $portal
 * @property string $state
 * @property string|null $storage
 * @property int|null $lun_count
 * @property-read Node $node
 */
class SanSession extends Model
{
    use RespectsAccessScope;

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
