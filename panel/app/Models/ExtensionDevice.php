<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\StorageHealth;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property string $name
 * @property string $host
 * @property int $port
 * @property string|null $username
 * @property string|null $password
 * @property string|null $public_key
 * @property array<string, mixed> $settings
 * @property bool $is_enabled
 * @property string $status
 * @property string|null $error
 * @property StorageHealth $health
 * @property array<string, string>|null $device
 * @property list<array{kind: string, id: string, label: string, health: string, details: array<string, string|int|float|bool>, problem: string|null}>|null $components
 * @property list<array{key: string, label: string, value: float, unit: string, component: string|null}>|null $metrics
 * @property array<string, mixed>|null $state
 * @property Carbon|null $read_at
 * @property Carbon|null $attempted_at
 * @property Carbon|null $next_read_at
 * @property string|null $claim which reading holds it
 * @property Carbon|null $claimed_until
 * @property-read Extension $extension
 * @property-read Node|null $node
 * @property-read Location|null $location
 */
class ExtensionDevice extends Model
{
    use HasPublicUuid, RespectsAccessScope;

    /** Not read yet, or not since it was changed. */
    public const string WAITING = 'waiting';

    public const string OK = 'ok';

    /** The panel could not run the extension: its files, version or the settings of the device. */
    public const string BLOCKED = 'blocked';

    protected $hidden = ['username', 'password', 'state', 'claim'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'username' => 'encrypted', 'password' => 'encrypted', 'port' => 'integer', 'settings' => 'array', 'is_enabled' => 'boolean',
            'health' => StorageHealth::class, 'device' => 'array', 'components' => 'array', 'metrics' => 'array', 'state' => 'array',
            'read_at' => 'datetime', 'attempted_at' => 'datetime', 'next_read_at' => 'datetime', 'claimed_until' => 'datetime',
        ];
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
