<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Exactly one target. A node rate overrides its location from starts_at on.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $node_id
 * @property int|null $location_id
 * @property string $timezone
 * @property string $valid_from
 * @property Carbon $starts_at
 * @property string $currency
 * @property string $price
 * @property string $vat
 * @property bool $inclusive
 * @property int $billing_day
 */
final class EnergyTariff extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'inclusive' => 'boolean', 'billing_day' => 'integer'];
    }

    /** @param Builder<static> $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('node_id', $scope->nodes)->orWhereIn('location_id', $scope->locations));
    }
}
