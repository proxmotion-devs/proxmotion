<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Hourly energy of one device. All reads follow the device's scope. */
final class EnergyHour extends Model
{
    use MassPrunable, RespectsAccessScope;

    public $timestamps = false;

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return self::query()->where('starts_at', '<', now()->subMonthsNoOverflow(24)->startOfHour());
    }

    /** @param Builder<static> $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn('extension_device_id', ExtensionDevice::query()->inScope($scope)->select('id'));
    }
}
