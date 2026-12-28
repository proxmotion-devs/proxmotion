<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An installed extension (docs/adr/0109 §8). Only Domain/Extensions/Extensions writes it.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $public_key
 * @property int|null $current_version_id
 * @property Carbon|null $created_at
 * @property-read ExtensionVersion|null $currentVersion
 */
class Extension extends Model
{
    public function getRouteKeyName(): string
    {
        return 'key';
    }

    /** @return BelongsTo<ExtensionVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(ExtensionVersion::class, 'current_version_id');
    }

    /** @return HasMany<ExtensionVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ExtensionVersion::class);
    }
}
