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
 * @property int $id
 * @property int $cluster_id
 * @property string $name
 * @property string $type
 * @property string|null $server
 * @property string|null $target
 * @property string|null $version
 * @property list<string> $content
 * @property list<string> $nodes
 * @property bool $disabled
 * @property bool $is_present
 * @property Carbon|null $missing_since
 * @property-read Cluster $cluster
 */
class NetworkStorage extends Model
{
    use RespectsAccessScope;

    /** Whether no node reaches it; set by DeviceStorages::lost() only. */
    public bool $lost_everywhere = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'nodes' => 'array',
            'disabled' => 'boolean',
            'is_present' => 'boolean',
            'missing_since' => 'datetime',
        ];
    }

    /** @return BelongsTo<Cluster, $this> */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    public function allows(Node $node): bool
    {
        return $this->nodes === [] || in_array($node->name, $this->nodes, true);
    }

    public function shareKey(): string
    {
        if ($this->server === null || $this->target === null) {
            return "id:{$this->id}";
        }

        return strtolower(rtrim($this->server, '/'))."\0".rtrim($this->target, '/');
    }

    /** @param  Builder<static>  $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $nodes = Node::query()->inScope($scope)->get(['cluster_id', 'name']);
        $query->whereIn('cluster_id', $nodes->pluck('cluster_id')->unique())
            ->where(function (Builder $visible) use ($nodes): void {
                $visible->whereJsonLength('nodes', 0);
                foreach ($nodes as $node) {
                    $visible->orWhere(fn (Builder $match) => $match->where('cluster_id', $node->cluster_id)
                        ->whereJsonContains('nodes', $node->name));
                }
            });
    }
}
