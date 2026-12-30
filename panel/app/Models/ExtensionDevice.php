<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Domain\Extensions\DeviceAlerts;
use App\Enums\StorageHealth;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A device an extension reads (docs/adr/0109 §9). Forms save what is entered
 * through Domain/Extensions/Devices; only DeviceReader writes what was read.
 *
 * @property int $id
 * @property string $uuid
 * @property int $extension_id
 * @property int|null $node_id
 * @property int|null $location_id
 * @property int|null $responsible_id the administrator who looks after it
 * @property string $name
 * @property string $host
 * @property int $port
 * @property string|null $username
 * @property string|null $password
 * @property string|null $public_key
 * @property array<string, mixed> $settings
 * @property bool $is_enabled
 * @property string $status
 * @property bool $read_requested
 * @property int $failed_readings
 * @property StorageHealth|null $alert_health
 * @property list<array{kind: string, severity: string|null, parts: list<string>}>|null $pending_notices
 * @property array<string, array<string, string>>|null $translations
 * @property string|null $error
 * @property StorageHealth $health
 * @property array<string, string>|null $device
 * @property list<array{kind: string, id: string, label: string, health: string, details: array<string, string|int|float|bool>, problem: string|null}>|null $components
 * @property list<array{key: string, label: string, value: float, unit: string, component: string|null}>|null $metrics
 * @property array<string, mixed>|null $state
 * @property array<string, array{label: string, unit: string, low_critical: float|null, low_warning: float|null, high_warning: float|null, high_critical: float|null}>|null $limits by the key of the figure
 * @property array<string, array{label: string, health: string, side?: string}>|null $limit_problems figures beyond their limits at the last good reading
 * @property list<array{time: int|null, severity: string, message: string}>|null $events the device's own log, null when it is not read
 * @property string $energy_source
 * @property string|null $energy_key
 * @property string|null $energy_unit
 * @property int|null $energy_version
 * @property string|null $energy_value
 * @property Carbon|null $energy_at
 * @property Carbon|null $read_at
 * @property Carbon|null $attempted_at
 * @property Carbon|null $next_read_at
 * @property string|null $claim which reading holds it
 * @property Carbon|null $claimed_until
 * @property-read Extension $extension
 * @property-read Node|null $node
 * @property-read Location|null $location
 * @property-read User|null $responsible
 */
class ExtensionDevice extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /** Not read yet, or not since it was changed. */
    public const string WAITING = 'waiting';

    public const string OK = 'ok';

    /** The panel could not run the extension: its files, version or the settings of the device. */
    public const string BLOCKED = 'blocked';

    protected $hidden = ['username', 'password', 'state', 'energy_value', 'energy_version', 'claim', 'pending_notices', 'translations'];

    protected static function booted(): void
    {
        static::updated(function (self $device): void {
            if ($device->wasChanged('is_enabled') && ! $device->is_enabled) {
                DeviceAlerts::stop([$device->id]);
            }
        });
        static::deleted(fn (self $device) => DeviceAlerts::stop([$device->id]));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'username' => 'encrypted', 'password' => 'encrypted', 'port' => 'integer', 'settings' => 'array', 'is_enabled' => 'boolean',
            'read_requested' => 'boolean', 'failed_readings' => 'integer', 'alert_health' => StorageHealth::class, 'pending_notices' => 'array', 'translations' => 'array',
            'health' => StorageHealth::class, 'device' => 'array', 'components' => 'array', 'metrics' => 'array', 'state' => 'array', 'limits' => 'array', 'limit_problems' => 'array', 'events' => 'array',
            'energy_at' => 'datetime', 'energy_version' => 'integer',
            'read_at' => 'datetime', 'attempted_at' => 'datetime', 'next_read_at' => 'datetime', 'claimed_until' => 'datetime',
        ];
    }

    /** @param Builder<static> $query */
    public function scopeMonitored(Builder $query): void
    {
        $query->where('is_enabled', true)->whereHas('extension', fn (Builder $extension) => $extension
            ->installed()->whereNotNull('current_version_id')->whereNull('disabled_at'));
    }

    /** @param Builder<static> $query */
    public function scopeNeedsAttention(Builder $query): void
    {
        $query->monitored()->where(fn (Builder $device) => $device
            ->whereIn('health', [StorageHealth::Warning, StorageHealth::Critical])
            ->orWhereNotIn('status', [self::OK, self::WAITING]));
    }

    /** @return BelongsTo<Extension, $this> */
    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }

    /** @return BelongsTo<Node, $this> */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /**
     * Storages an administrator chose; Domain/Extensions/DeviceStorages adds those at the same address.
     *
     * @return BelongsToMany<NetworkStorage, $this>
     */
    public function networkStorages(): BelongsToMany
    {
        return $this->belongsToMany(NetworkStorage::class, 'extension_device_storages');
    }

    /** @return HasMany<ExtensionReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(ExtensionReading::class);
    }

    /** A device without a node or location belongs to administrators who reach everything. */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->where(fn (Builder $query) => $query->whereIn($query->qualifyColumn('node_id'), $scope->nodes)
            ->orWhere(fn (Builder $query) => $query->whereNull($query->qualifyColumn('node_id'))->whereIn($query->qualifyColumn('location_id'), $scope->locations)));
    }
}
