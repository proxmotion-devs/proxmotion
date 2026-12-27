<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CapacityResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * What one node, storage or IPv4 pool held on one day of the panel's time
 * zone (docs/adr/0094). Written by CapacityHistory only.
 *
 * @property int $id
 * @property CarbonImmutable $day
 * @property CapacityResource $resource
 * @property int $subject_id id of the node, storage or IP pool; a shared storage's lowest id in its cluster
 * @property float $used
 * @property float $capacity
 */
class CapacitySample extends Model
{
    use MassPrunable;

    private const int KEPT_DAYS = 400;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'day' => 'immutable_date',
            'resource' => CapacityResource::class,
            'used' => 'float',
            'capacity' => 'float',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('day', '<', now()->subDays(self::KEPT_DAYS)->toDateString());
    }
}
