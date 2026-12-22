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
 * A Linux/OVS bridge on a node. Read-only: maintained by the cluster sync.
 *
 * @property int $id
 * @property int $node_id
 * @property string $name
 * @property bool $is_active
 * @property bool $is_vlan_aware
 * @property string|null $cidr
 * @property string|null $comments
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Node $node
 */
class NetworkBridge extends Model
{
    use RespectsAccessScope;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_vlan_aware' => 'boolean',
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
     * Whether an untagged card on this bridge of the node would carry every
     * VLAN: a VLAN-aware bridge gives it all tags unless `trunks` names the
     * allowed ones, and the VM firewall does not look into tagged frames.
     * Other bridges refuse `trunks`, and the guest does not start.
     */
    public static function needsClosedTrunk(?int $nodeId, ?string $bridge): bool
    {
        return $nodeId !== null && $bridge !== null
            && self::query()->where('node_id', $nodeId)->where('name', $bridge)->where('is_vlan_aware', true)->exists();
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
