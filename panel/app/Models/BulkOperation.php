<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\BulkItemStatus;
use App\Enums\BulkOperationKind;
use App\Enums\BulkOperationStatus;
use App\Enums\Permission;
use App\Enums\PowerAction;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One operation an administrator started on many servers (docs/adr/0093).
 * Only BulkOperations writes it.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $user_id whose rights it runs with; the last one who tried it again
 * @property int|null $requester_id who sent the form
 * @property BulkOperationKind $kind
 * @property BulkOperationStatus $status
 * @property array{action?: string, automatic?: bool, routed_confirmed?: bool} $options
 * @property int $concurrency
 * @property int|null $source_node_id the node being emptied
 * @property string|null $source_storage the storage of that node being emptied
 * @property string|null $ip_address
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property-read User|null $user
 * @property-read Node|null $sourceNode
 */
class BulkOperation extends Model
{
    use HasPublicUuid, MassPrunable, RespectsAccessScope;

    public const int KEEP_DAYS = 180;

    public const int MAX_SERVERS = 100;

    public const int MAX_CONCURRENCY = 10;

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('finished_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    protected function casts(): array
    {
        return [
            'kind' => BulkOperationKind::class,
            'status' => BulkOperationStatus::class,
            'options' => 'array',
            'concurrency' => 'integer',
            'finished_at' => 'datetime',
        ];
    }

    public function powerAction(): ?PowerAction
    {
        return PowerAction::tryFrom($this->options['action'] ?? '');
    }

    /** What an administrator needs to start or steer it: the same as for one server. */
    public function permission(): Permission
    {
        return self::permissionFor($this->kind, $this->powerAction(), $this->source_node_id !== null);
    }

    public static function permissionFor(BulkOperationKind $kind, ?PowerAction $action, bool $evacuation): Permission
    {
        return match ($kind) {
            BulkOperationKind::Power => Permission::from('servers.power.'.($action ?? PowerAction::Stop)->value),
            BulkOperationKind::Move => $evacuation ? Permission::NodesEvacuate : Permission::ServersMove,
            BulkOperationKind::MoveDisk => Permission::ServersDiskMove,
        };
    }

    /** @return HasMany<BulkOperationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BulkOperationItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Node, $this> */
    public function sourceNode(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'source_node_id')->withTrashed();
    }

    public function hasOpenItems(): bool
    {
        return $this->items()->whereIn('status', BulkItemStatus::open())->exists();
    }

    /**
     * Only operations whose servers are all in the scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereDoesntHave('items', fn (Builder $items) => $items
            ->whereNull('server_id')
            ->orWhereHas('server', fn (Builder $server) => $server->whereNotIn('node_id', $scope->nodes)));
    }
}
