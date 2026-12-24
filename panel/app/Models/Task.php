<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\AccessScope;
use App\Domain\Servers\ReinstallLimits;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Concerns\HasPublicUuid;
use App\Models\Concerns\RespectsAccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A long-running operation on a server (create, suspend, terminate…) and its
 * step-by-step progress. Steps are recorded so an interrupted run can be
 * inspected and resumed.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property int|null $node_id the node the server was on when the task was queued (null before 2026-12-16)
 * @property int|null $user_id
 * @property int|null $api_token_id
 * @property int|null $os_template_id the OS template a create or reinstall installs (TaskEstimates)
 * @property int|null $server_move_id the move a move task carries out (docs/adr/0037)
 * @property TaskType $type
 * @property TaskStatus $status
 * @property list<array{key: string, status: string, message: string|null, started_at?: string|null, finished_at: string|null}> $steps started_at is missing on steps recorded before 2026-10-20
 * @property array<string, mixed>|null $input plain inputs of the task, e.g. addresses to release
 * @property array{actor: string|null, actor_type: string, place: array<string, scalar|list<string>|null>, facts: array<string, scalar|list<string>|null>, before?: array<string, scalar|list<string>|null>, changes: list<array{field: string, from: scalar|list<string>|null, to: scalar|list<string>|null}>}|null $details names and values of its time (TaskDetails); null for tasks before 1.0.9
 * @property string|null $secret encrypted input of the task (a chosen root password); cleared once used
 * @property string|null $stage the stage a staged task (create, reinstall) is in (docs/adr/0032)
 * @property array<string, mixed>|null $stage_state what the current stage remembers between runs
 * @property int $dispatch how often the task was queued again; older jobs of it do nothing
 * @property int $claimed_dispatch the highest dispatch generation claimed by a worker
 * @property Carbon|null $dispatch_due_at when an unclaimed job delivery is due
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $heartbeat_at when a run of the task last made progress
 * @property Carbon|null $deadline_at when a staged task fails if it has not finished
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Server $server
 * @property-read Node|null $node
 * @property-read ServerMove|null $move
 * @property-read User|null $user
 * @property-read ApiToken|null $apiToken
 */
class Task extends Model
{
    use HasPublicUuid, MassPrunable, RespectsAccessScope;

    public const int KEEP_DAYS = 180;

    protected $hidden = ['secret'];

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->whereIn('status', [TaskStatus::Succeeded, TaskStatus::Failed])
            ->whereNotNull('finished_at')
            ->where(fn (Builder $query) => $query
                ->where('finished_at', '<', now()->subDays(ReinstallLimits::MAX_PERIOD_DAYS))
                ->orWhere(fn (Builder $q) => $q
                    ->where('finished_at', '<', now()->subDays(self::KEEP_DAYS))
                    ->where(fn (Builder $r) => $r
                        ->where('type', '!=', TaskType::Reinstall)
                        ->orWhereNull('api_token_id'))))
            ->whereDoesntHave('move', fn (Builder $query) => $query
                ->whereNotNull('settling_at')
                ->orWhere(fn (Builder $q) => $q->whereNotNull('migrated_at')->whereNull('recorded_at')))
            ->whereDoesntHave('server', fn (Builder $query) => $query->where('status', ServerStatus::Error));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TaskType::class,
            'status' => TaskStatus::class,
            'steps' => 'array',
            'secret' => 'encrypted',
            'input' => 'array',
            'details' => 'array',
            'stage_state' => 'array',
            'dispatch' => 'integer',
            'claimed_dispatch' => 'integer',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'dispatch_due_at' => 'datetime',
            'deadline_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Record that a slow step started, so progress shows what is happening.
     * completeStep() replaces the entry.
     */
    public function startStep(string $key): void
    {
        $steps = array_values(array_filter($this->steps, fn (array $step) => $step['key'] !== $key));
        $steps[] = ['key' => $key, 'status' => 'running', 'message' => null, 'started_at' => now()->toIso8601String(), 'finished_at' => null];

        $this->forceFill(['steps' => $steps])->save();
    }

    /**
     * Record that a step finished (or was skipped because it was already done).
     * A step that was not started with startStep() began when the step before
     * it finished, or when the task started.
     */
    public function completeStep(string $key, ?string $message = null): void
    {
        $started = null;
        $previous = null;

        foreach ($this->steps as $step) {
            if ($step['key'] === $key && $step['status'] === 'running') {
                $started = $step['started_at'] ?? null;
            } elseif (($step['finished_at'] ?? null) !== null && ($previous === null || $step['finished_at'] > $previous)) {
                $previous = $step['finished_at'];
            }
        }

        $steps = array_values(array_filter($this->steps, fn (array $step) => $step['key'] !== $key));
        $steps[] = [
            'key' => $key,
            'status' => 'done',
            'message' => $message,
            'started_at' => $started ?? $previous ?? $this->started_at?->toIso8601String() ?? now()->toIso8601String(),
            'finished_at' => now()->toIso8601String(),
        ];

        $this->forceFill(['steps' => $steps])->save();
    }

    /**
     * The steps with those still running marked failed, for a task that ends
     * as failed or cancelled: they never finished, and left running they
     * read as if they still were.
     *
     * @return list<array{key: string, status: string, message: string|null, started_at?: string|null, finished_at: string|null}>
     */
    public function stepsClosed(): array
    {
        return array_map(fn (array $step) => $step['status'] === 'running'
            ? [...$step, 'status' => 'failed', 'finished_at' => now()->toIso8601String()]
            : $step, $this->steps);
    }

    public function hasCompleted(string $key): bool
    {
        foreach ($this->steps as $step) {
            if ($step['key'] === $key && $step['status'] === 'done') {
                return true;
            }
        }

        return false;
    }

    /**
     * Something the current stage remembers between runs (docs/adr/0032).
     */
    public function stageValue(string $key): mixed
    {
        return $this->stage_state[$key] ?? null;
    }

    /**
     * Remember values for the current stage (null forgets one) and save.
     *
     * @param  array<string, mixed>  $values
     */
    public function rememberForStage(array $values): void
    {
        $state = array_filter([...$this->stage_state ?? [], ...$values], fn (mixed $value) => $value !== null);

        $this->forceFill(['stage_state' => $state === [] ? null : $state])->save();
    }

    /**
     * Keep a plain input for later stages (null removes it) and save.
     */
    public function rememberInput(string $key, mixed $value): void
    {
        $input = $this->input ?? [];

        if ($value === null) {
            unset($input[$key]);
        } else {
            $input[$key] = $value;
        }

        $this->forceFill(['input' => $input === [] ? null : $input])->save();
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * The node the server was on when the task was queued, also one removed since.
     *
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class)->withTrashed();
    }

    /**
     * The administrator who started the task, if one did.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The billing system's API token that started the task, if one did.
     *
     * @return BelongsTo<ApiToken, $this>
     */
    public function apiToken(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class);
    }

    /**
     * @return BelongsTo<ServerMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(ServerMove::class, 'server_move_id');
    }

    /**
     * Its part of an administrator's resource scope (docs/adr/0067 §2.3).
     *
     * @param  Builder<static>  $query
     */
    protected static function restrictToScope(Builder $query, AccessScope $scope): void
    {
        $query->whereIn($query->qualifyColumn('server_id'), fn ($servers) => $servers->select('id')->from('servers')->whereIn('node_id', $scope->nodes));
    }
}
