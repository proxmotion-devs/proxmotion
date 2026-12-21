<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Domain\Access\AccessScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * A record of the infrastructure an administrator may have outside their
 * resource scope (docs/adr/0067 §2.3). Call inScope() on every query whose
 * rows are shown to an administrator; never on queries that allocate or
 * protect, which must see everything.
 */
trait RespectsAccessScope
{
    /**
     * @param  Builder<static>  $query
     */
    public function scopeInScope(Builder $query, ?AccessScope $scope = null): void
    {
        $scope ??= AccessScope::current();

        if (! $scope->unrestricted) {
            static::restrictToScope($query, $scope);
        }
    }

    /**
     * @param  Builder<static>  $query
     */
    abstract protected static function restrictToScope(Builder $query, AccessScope $scope): void;
}
