<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\NodePoolKind;
use App\Enums\StorageHealth;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodePool;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the *Storage pools* page (docs/adr/0102). */
class NodePoolIndexRequest extends FormRequest
{
    public const array STATES = ['all', 'attention', 'missing', 'unused'];

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(self::STATES)],
            'kind' => ['nullable', Rule::enum(NodePoolKind::class)],
            'cluster' => ['nullable', 'uuid'],
            'node' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{state: string, kind: string|null, cluster: string|null, node: string|null, search: string|null} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return ['state' => $text('state') ?? 'all', 'kind' => $text('kind'), 'cluster' => $text('cluster'), 'node' => $text('node'), 'search' => $text('search')];
    }

    /**
     * The pools of the nodes the administrator may see that match, the worst first.
     *
     * @return Builder<NodePool>
     */
    public function pools(): Builder
    {
        $filters = $this->filters();
        $search = $filters['search'] === null ? null : mb_strtolower($filters['search']);

        return self::visible()
            ->when($filters['kind'] !== null, fn (Builder $query) => $query->where('kind', $filters['kind']))
            ->when($filters['cluster'] !== null, fn (Builder $query) => $query->whereIn('node_id', Node::query()->inScope()
                ->whereIn('cluster_id', Cluster::query()->inScope()->where('uuid', $filters['cluster'])->select('id'))->select('id')))
            ->when($filters['node'] !== null, fn (Builder $query) => $query->whereIn('node_id', Node::query()->inScope()->where('uuid', $filters['node'])->select('id')))
            ->when($filters['state'] !== 'all', fn (Builder $query) => self::state($query, $filters['state']))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereRaw("lower(name) like ? escape '!'", [Like::contains((string) $search)])
                ->orWhereRaw("lower(volume_group) like ? escape '!'", [Like::contains((string) $search)])
                ->orWhereRaw("lower(storages) like ? escape '!'", [Like::contains((string) $search)])
                ->orWhereRaw("lower(devices) like ? escape '!'", [Like::contains((string) $search)])
                // JSON on SQLite and MariaDB can escape the slashes in a device path.
                ->orWhereRaw("lower(devices) like ? escape '!'", [Like::contains(str_replace('/', '\/', (string) $search))])))
            ->orderByRaw("case health when 'critical' then 0 when 'warning' then 1 else 2 end")
            ->orderBy('node_id')->orderBy('name')->orderBy('id');
    }

    /** @return array<string, int> how many pools each state has, without the other filters */
    public static function counts(): array
    {
        $counts = [];

        foreach (self::STATES as $state) {
            $counts[$state] = ($state === 'all' ? self::visible() : self::state(self::visible(), $state))->count();
        }

        return $counts;
    }

    /** @return Builder<NodePool> */
    private static function visible(): Builder
    {
        return NodePool::query()->inScope()->whereIn('node_id', Node::query()
            ->whereHas('cluster', fn (Builder $query) => $query->whereNull('deleted_at'))->select('id'));
    }

    /**
     * @param  Builder<NodePool>  $query
     * @return Builder<NodePool>
     */
    private static function state(Builder $query, string $state): Builder
    {
        return match ($state) {
            'attention' => $query->whereIn('health', [StorageHealth::Warning, StorageHealth::Critical]),
            'missing' => $query->where('is_present', false),
            'unused' => $query->where('is_present', true)->whereJsonLength('storages', 0),
            default => $query,
        };
    }
}
