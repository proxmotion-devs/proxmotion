<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use App\Notifications\AdminAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A notification of the panel (docs/adr/0096): what happened, whether it is
 * over or someone took care of it, and where it was sent. Kept for 90 days.
 *
 * @property int $id
 * @property string $uuid
 * @property NotificationEvent $event
 * @property string $severity critical, warning or info
 * @property string $subject English key
 * @property array<string, string|int> $replace
 * @property list<array{0: string, 1?: array<string, string|int>}> $lines
 * @property string|null $url
 * @property string $permission
 * @property string|null $also_permission
 * @property bool $is_scoped whether only administrators with its place in their scope see it
 * @property int|null $location_id
 * @property int|null $cluster_id
 * @property int|null $node_id
 * @property string|null $dedup_key what the same trouble has in common
 * @property int $occurrences
 * @property bool $is_quiet came back within the throttle window, so nobody was told
 * @property Carbon|null $first_at
 * @property Carbon|null $last_at
 * @property Carbon|null $sent_at when it was last sent anywhere
 * @property Carbon|null $acknowledged_at
 * @property string|null $acknowledged_by
 * @property Carbon|null $resolved_at
 */
class Notice extends Model
{
    use HasPublicUuid, MassPrunable, RespectsAccessScope;

    public const int KEEP_DAYS = 90;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'event' => NotificationEvent::class,
            'replace' => 'array',
            'lines' => 'array',
            'is_scoped' => 'boolean',
            'is_quiet' => 'boolean',
            'occurrences' => 'integer',
            'first_at' => 'datetime',
            'last_at' => 'datetime',
            'sent_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('last_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /**
     * Neither over nor taken care of.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('acknowledged_at')->whereNull('resolved_at');
    }

    /**
     * Those a user may see: they hold the permissions and have its place in their scope.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $held = array_map(fn (Permission $permission): string => $permission->value, $viewer->permissions());
        $query->whereIn('permission', $held)
            ->where(fn (Builder $query) => $query->whereNull('also_permission')->orWhereIn('also_permission', $held))
            ->inScope(AccessScope::for($viewer));
    }

    /** @param  Builder<static>  $query */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->where(function (Builder $query) use ($scope): void {
            $query->where('is_scoped', false)
                ->orWhereIn('node_id', $scope->nodes)
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereIn('cluster_id', $scope->clusters))
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereNull('cluster_id')->whereIn('location_id', $scope->locations));
        });
    }

    /** The message as it is sent. */
    public function alert(string $kind = 'new', ?AccessScope $scope = null): AdminAlert
    {
        $lines = $kind === 'recovered' ? [] : $this->lines;
        if ($this->event === NotificationEvent::StorageUnhealthy) {
            $scope ??= AccessScope::current();
            foreach ($lines as $index => $line) {
                // The cluster notice is shared. A recipient sees only their nodes (ADR 0104).
                if (! isset($line[1]['network_nodes'])) {
                    continue;
                }
                $ids = array_map('intval', explode(',', (string) $line[1]['network_nodes']));
                $visible = $scope->unrestricted ? $ids : array_intersect($ids, $scope->nodes);
                if ($visible === []) {
                    unset($lines[$index]);

                    continue;
                }

                unset($lines[$index][1]['network_nodes']);
                if (isset($line[1]['count'])) {
                    $lines[$index][1]['count'] = count($visible);
                }
            }
        }

        $alert = new AdminAlert($this->event, $this->subject, $this->replace, array_values($lines), $this->url);
        $alert->kind = $kind;
        $alert->notice = $this->uuid;

        return $alert;
    }

    /** @return HasMany<NoticeDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NoticeDelivery::class);
    }
}
