<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Extensions\DeviceAlerts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An installed extension (docs/adr/0109 §8). Only Domain/Extensions/Extensions writes it.
 *
 * @property list<int>|null $module_roles
 * @property string|null $module_job
 * @property bool $module_billing
 * @property list<int>|null $module_nodes
 * @property list<string>|null $module_feeds
 * @property int|null $module_scheduler_id
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string $public_key
 * @property int|null $current_version_id
 * @property Carbon|null $disabled_at
 * @property Carbon|null $uninstalled_at only the history of its devices is left
 * @property Carbon|null $created_at
 * @property-read ExtensionVersion|null $currentVersion
 */
class Extension extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $extension): void {
            if ($extension->isDirty(['current_version_id', 'disabled_at', 'uninstalled_at'])) {
                $extension->module_job = null;
            }
            if ($extension->isDirty('current_version_id')) {
                $extension->module_billing = false;
                $extension->module_feeds = null;
                $extension->module_scheduler_id = null;
            }
        });
        static::updated(function (self $extension): void {
            if ($extension->wasChanged(['disabled_at', 'uninstalled_at']) && ($extension->disabled_at !== null || $extension->uninstalled_at !== null)) {
                DeviceAlerts::stop($extension->devices()->pluck('id')->all());
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['module_roles' => 'array', 'module_billing' => 'boolean', 'module_feeds' => 'array', 'module_nodes' => 'array', 'disabled_at' => 'datetime', 'uninstalled_at' => 'datetime'];
    }

    /** @param Builder<Extension> $query */
    public function scopeInstalled(Builder $query): void
    {
        $query->whereNull('extensions.uninstalled_at');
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

    public function admits(User $user): bool
    {
        return $this->module_roles === null || in_array($user->role_id, $this->module_roles, true);
    }

    /** @return HasMany<ModuleValue, $this> */
    public function moduleValues(): HasMany
    {
        return $this->hasMany(ModuleValue::class);
    }

    /** @return HasMany<ExtensionDevice, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(ExtensionDevice::class);
    }
}
