<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Domain\Errors\ErrorCode;
use App\Enums\Permission;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * One kind of failure of one record (docs/adr/0073). Written only by
 * App\Domain\Errors\ErrorRecorder; read by administrators only through
 * visibleTo(). The placement ids are a snapshot of when it happened.
 *
 * @property int $id
 * @property string $uuid
 * @property string $fingerprint
 * @property string $code
 * @property string $severity critical, error or warning
 * @property string $permission what an administrator must hold to see it
 * @property string $source
 * @property string|null $operation
 * @property string|null $subject_type
 * @property string|null $subject_uuid
 * @property string|null $subject_label
 * @property int|null $billing_system_id
 * @property int|null $location_id
 * @property int|null $cluster_id
 * @property int|null $node_id
 * @property string|null $summary
 * @property array<string, string>|null $parameters
 * @property int $occurrences how often it happened, also without a sample
 * @property int $generation grows with every new occurrence; what a resolution refers to
 * @property int $opened_generation the generation it was first seen with, or seen again after it had recovered
 * @property string|null $recent_references the latest reference numbers shown for it, the newest last
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $recovered_at
 */
class ErrorGroup extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    public $timestamps = false;

    /** How many reference numbers are kept besides those of the samples. */
    public const int REFERENCES = 50;

    public const array SEVERITIES = ['critical', 'error', 'warning'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'occurrences' => 'integer',
            'generation' => 'integer',
            'opened_generation' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'recovered_at' => 'datetime',
        ];
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::tryFrom($this->code) ?? ErrorCode::Unknown;
    }

    /**
     * Errors a user may see: they hold the permission to view the record it
     * is about, and its node, else cluster, else location is in their scope.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->whereIn('permission', array_map(fn (Permission $permission): string => $permission->value, $viewer->permissions()));
        $query->inScope(AccessScope::for($viewer));
    }

    /**
     * Errors without a placement are only for unrestricted users (docs/adr/0073 §4).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->where(function (Builder $query) use ($scope): void {
            $query->whereIn('node_id', $scope->nodes)
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereIn('cluster_id', $scope->clusters))
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereNull('cluster_id')->whereIn('location_id', $scope->locations));
        });
    }

    /**
     * Not resolved by this user since it last happened.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnresolvedFor(Builder $query, User $viewer): void
    {
        $query->whereNotExists(self::resolution($viewer));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeResolvedFor(Builder $query, User $viewer): void
    {
        $query->whereExists(self::resolution($viewer));
    }

    /**
     * @return \Closure(QueryBuilder): void
     */
    private static function resolution(User $viewer): \Closure
    {
        return function (QueryBuilder $query) use ($viewer): void {
            $query->from('error_resolutions')
                ->whereColumn('error_resolutions.error_group_id', 'error_groups.id')
                ->whereColumn('error_resolutions.generation', '>=', 'error_groups.generation')
                ->where('error_resolutions.user_id', $viewer->id);
        };
    }

    /**
     * @return HasMany<ErrorOccurrence, $this>
     */
    public function samples(): HasMany
    {
        return $this->hasMany(ErrorOccurrence::class);
    }
}
