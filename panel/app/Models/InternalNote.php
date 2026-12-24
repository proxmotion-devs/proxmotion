<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A note staff keep on a server, node or cluster (docs/adr/0091). Never part
 * of the billing API, webhooks or anything a customer sees.
 *
 * @property int $id
 * @property string $uuid
 * @property class-string<Server|Node|Cluster> $subject_type
 * @property int $subject_id
 * @property int|null $user_id
 * @property string $author the author's name when it was written
 * @property string $body plain text
 * @property bool $is_pinned
 * @property string|null $edited_by
 * @property Carbon|null $edited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server|Node|Cluster|null $subject
 * @property-read User|null $user
 */
class InternalNote extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_pinned' => 'boolean', 'edited_at' => 'datetime'];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $q) => $q->where('subject_type', (new Node)->getMorphClass())->whereIn('subject_id', $scope->nodes))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', (new Cluster)->getMorphClass())->whereIn('subject_id', $scope->clusters))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', (new Server)->getMorphClass())
                ->whereIn('subject_id', fn ($servers) => $servers->select('id')->from('servers')->whereIn('node_id', $scope->nodes))));
    }
}
