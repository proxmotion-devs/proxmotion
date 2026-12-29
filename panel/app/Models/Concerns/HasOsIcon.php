<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Domain\Infrastructure\OsIcons;
use Illuminate\Support\Facades\DB;

/**
 * `icon_source` and `icon_value` (docs/adr/0114). An uploaded picture no
 * longer used is deleted once the change is certain.
 *
 * @property string|null $icon_source one of OsIcons::SOURCES, null for the inherited or built-in icon
 * @property string|null $icon_value the built-in icon's key, the stored file's name or the address
 */
trait HasOsIcon
{
    protected static function bootHasOsIcon(): void
    {
        static::updated(static function (self $model): void {
            if ($model->wasChanged(['icon_source', 'icon_value'])) {
                self::forgetIcon($model->getOriginal('icon_source'), $model->getOriginal('icon_value'));
            }
        });
        static::deleted(static fn (self $model) => self::forgetIcon($model->icon_source, $model->icon_value));
    }

    private static function forgetIcon(mixed $source, mixed $value): void
    {
        if ($source === 'upload' && is_string($value)) {
            DB::afterCommit(static fn () => OsIcons::delete($value));
        }
    }
}
