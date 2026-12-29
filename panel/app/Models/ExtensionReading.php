<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The figures of a device: one reading, or an hour or a day of them
 * (docs/adr/0109 §9). Only Domain/Extensions/DeviceHistory writes it.
 *
 * @property int $id
 * @property int $extension_device_id
 * @property string $resolution
 * @property Carbon $starts_at
 * @property array<string, mixed> $figures
 */
class ExtensionReading extends Model
{
    use MassPrunable;

    public const string RAW = 'raw';

    public const string HOUR = 'hour';

    public const string DAY = 'day';

    /** Days each resolution is kept. */
    public const array KEPT = [self::RAW => 30, self::HOUR => 760, self::DAY => 760];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'figures' => 'array'];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where(function (Builder $query): void {
            foreach (self::KEPT as $resolution => $days) {
                $query->orWhere(fn (Builder $old) => $old->where('resolution', $resolution)->where('starts_at', '<', now()->subDays($days)));
            }
        });
    }
}
