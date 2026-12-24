<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\Cluster;
use App\Models\Server;
use App\Models\Task;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the *Tasks* page. */
class TaskIndexRequest extends FormRequest
{
    public const array STATES = ['all', 'active', 'failed', 'succeeded'];

    public const array ACTORS = ['staff', 'api', 'panel'];

    /** Days back; tasks are kept 180 days (longer for some). */
    public const array PERIODS = [1, 7, 30, 90];

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(self::STATES)],
            'type' => ['nullable', Rule::enum(TaskType::class)],
            'actor' => ['nullable', Rule::in(self::ACTORS)],
            'days' => ['nullable', 'integer', Rule::in(self::PERIODS)],
            'cluster' => ['nullable', 'uuid'],
            'server' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array{state: string, type: string|null, actor: string|null, days: int|null, cluster: string|null, server: string|null, search: string|null}
     */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return [
            'state' => $text('state') ?? 'all',
            'type' => $text('type'),
            'actor' => $text('actor'),
            'days' => $this->filled('days') ? $this->integer('days') : null,
            'cluster' => $text('cluster'),
            'server' => $text('server'),
            'search' => $text('search'),
        ];
    }

    /**
     * The tasks the administrator may see that match, newest first.
     *
     * @return Builder<Task>
     */
    public function tasks(): Builder
    {
        $filters = $this->filters();
        $search = $filters['search'];

        return Task::query()->inScope()
            ->when($filters['state'] === 'active', fn (Builder $query) => $query->whereIn('status', [TaskStatus::Queued, TaskStatus::Running]))
            ->when(in_array($filters['state'], ['failed', 'succeeded'], true), fn (Builder $query) => $query->where('status', $filters['state']))
            ->when($filters['type'] !== null, fn (Builder $query) => $query->where('type', $filters['type']))
            ->when($filters['actor'] === 'staff', fn (Builder $query) => $query->whereNotNull('user_id'))
            ->when($filters['actor'] === 'api', fn (Builder $query) => $query->whereNotNull('api_token_id'))
            ->when($filters['actor'] === 'panel', fn (Builder $query) => $query->whereNull('user_id')->whereNull('api_token_id'))
            ->when($filters['days'] !== null, fn (Builder $query) => $query->where('created_at', '>=', now()->subDays((int) $filters['days'])))
            ->when($filters['cluster'] !== null || $filters['server'] !== null || $search !== null, fn (Builder $query) => $query->whereIn('server_id', Server::query()->inScope()
                ->when($filters['cluster'] !== null, fn (Builder $servers) => $servers->whereIn('cluster_id', Cluster::query()->inScope()->where('uuid', $filters['cluster'])->select('id')))
                ->when($filters['server'] !== null, fn (Builder $servers) => $servers->where('uuid', $filters['server']))
                ->when($search !== null, fn (Builder $servers) => $servers->where(fn (Builder $match) => $match
                    ->whereRaw("hostname like ? escape '!'", [Like::contains((string) $search)])
                    ->orWhere('external_id', $search)
                    ->when(ctype_digit((string) $search) && strlen((string) $search) < 10, fn (Builder $number) => $number->orWhere('vmid', (int) $search))))
                ->select('id')))
            ->latest('id');
    }
}
