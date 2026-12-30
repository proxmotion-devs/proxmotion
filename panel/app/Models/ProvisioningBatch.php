<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\TaskStatus;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $quantity
 * @property Carbon|null $created_at
 * @property array{location: string, package?: string, os_template: string, network_model: string, spec_hash?: string, resources?: array{cpu_cores: int, memory_mib: int, disk_gib: int, ipv4_count: int, ipv6_count: int}} $configuration
 * @property-read User|null $user
 */
class ProvisioningBatch extends Model
{
    use HasPublicUuid, MassPrunable, RespectsAccessScope;

    public const int KEEP_DAYS = 180;

    protected $fillable = ['user_id', 'request_uuid', 'configuration', 'quantity'];

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->whereDoesntHave('items', fn (Builder $query) => $query->whereNull('server_id')->whereNull('task_id')->whereNull('error'))
            ->whereDoesntHave('items.task', fn (Builder $query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running]));
    }

    protected function casts(): array
    {
        return ['configuration' => 'array'];
    }

    /** @return HasMany<ProvisioningBatchItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ProvisioningBatchItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Only orders for a location in the scope whose servers are all in it (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn('configuration->location', Location::query()->whereIn('id', $scope->locations)->pluck('uuid'))
            ->whereDoesntHave('items', fn (Builder $items) => $items
                ->whereHas('server', fn (Builder $server) => $server->whereNotIn('node_id', $scope->nodes)));
    }
}
