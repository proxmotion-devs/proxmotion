<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Domain\Audit\AuditSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * Who did what, and to which record (docs/adr/0067 §5). Entries are only
 * ever added: the model refuses updates and deletes, and only the retention
 * clean-up removes old rows, through the query builder.
 * Never put secrets (passwords, tickets, tokens) into `properties`.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $api_token_id
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $ip_address
 * @property array<string, mixed>|null $properties
 * @property string|null $actor_uuid
 * @property string|null $actor_name
 * @property string|null $actor_email
 * @property string|null $actor_role
 * @property string|null $source admin, api, system, scheduler or cli; null for entries written before 1.1.0
 * @property string|null $user_agent
 * @property string|null $result succeeded, failed or refused; null for entries written before 1.1.0
 * @property string|null $result_message an English key, never a secret
 * @property string|null $subject_uuid
 * @property string|null $subject_label
 * @property int|null $subject_vmid
 * @property list<string>|null $subject_addresses
 * @property int|null $location_id
 * @property int|null $cluster_id
 * @property int|null $node_id
 * @property int|null $task_id
 * @property int|null $billing_system_id
 * @property Carbon|null $created_at
 * @property-read User|null $user
 * @property-read ApiToken|null $apiToken
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public const array SOURCES = ['admin', 'api', 'system', 'scheduler', 'cli'];

    public const array RESULTS = ['succeeded', 'failed', 'refused'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries are never changed.'));
        static::deleting(fn () => throw new LogicException('Audit log entries are never deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'subject_addresses' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  'succeeded'|'failed'|'refused'  $result
     * @param  'admin'|'api'|'system'|'scheduler'|'cli'|null  $source  null: worked out from how the panel runs
     */
    public static function record(
        string $action,
        User|ApiToken|null $actor,
        ?Model $subject = null,
        array $properties = [],
        ?string $ipAddress = null,
        string $result = 'succeeded',
        ?string $message = null,
        ?string $source = null,
    ): self {
        $subjectSnapshot = AuditSnapshot::subject($subject);
        $actorSnapshot = AuditSnapshot::actor($actor);
        $billingSystem = $actorSnapshot['billing_system_id'] ?? $subjectSnapshot['server_billing_system_id'];
        unset($subjectSnapshot['server_billing_system_id'], $actorSnapshot['billing_system_id']);

        $entry = new self;
        $entry->forceFill([
            'user_id' => $actor instanceof User ? $actor->id : null,
            'api_token_id' => $actor instanceof ApiToken ? $actor->id : null,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'ip_address' => $ipAddress,
            'properties' => $properties === [] ? null : $properties,
            'source' => $source ?? self::source($actor),
            'user_agent' => self::userAgent(),
            'result' => $result,
            'result_message' => $message === null ? null : Str::limit($message, 250),
            'billing_system_id' => $billingSystem,
            ...$actorSnapshot,
            ...$subjectSnapshot,
        ])->save();

        return $entry;
    }

    /**
     * Entries a user may read (§5.5): every entry when they see all
     * infrastructure; otherwise their own, and those whose node, else
     * cluster, else location is in their scope. Entries without any
     * placement are only for unrestricted users.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $scope = AccessScope::for($viewer);

        if ($scope->unrestricted) {
            return;
        }

        $query->where(function (Builder $query) use ($scope, $viewer): void {
            $query->where('user_id', $viewer->id)
                ->orWhereIn('node_id', $scope->nodes)
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereIn('cluster_id', $scope->clusters))
                ->orWhere(fn (Builder $query) => $query->whereNull('node_id')->whereNull('cluster_id')->whereIn('location_id', $scope->locations));
        });
    }

    /**
     * @return 'admin'|'api'|'system'|'cli'
     */
    private static function source(User|ApiToken|null $actor): string
    {
        if ($actor instanceof ApiToken) {
            return 'api';
        }

        $route = app()->bound('request') ? request()->route() : null;

        if ($route !== null) {
            return str_starts_with((string) $route->getName(), 'api.') ? 'api' : 'admin';
        }

        $command = $_SERVER['argv'][1] ?? '';

        return is_string($command) && str_starts_with($command, 'queue:') ? 'system' : 'cli';
    }

    private static function userAgent(): ?string
    {
        if (! app()->bound('request') || request()->route() === null) {
            return null;
        }

        $agent = request()->userAgent();

        return is_string($agent) && $agent !== '' ? Str::limit($agent, 250, '') : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ApiToken, $this>
     */
    public function apiToken(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
