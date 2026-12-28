<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\SmartState;
use App\Enums\StorageHealth;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\NodeDisk;
use App\Support\Database\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the *Physical disks* page (docs/adr/0101). */
class NodeDiskIndexRequest extends FormRequest
{
    /** What to show: everything, disks with a problem, new ones, missing ones, or those whose SMART request failed. */
    public const array STATES = ['all', 'attention', 'new', 'missing', 'unread'];

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(self::STATES)],
            'cluster' => ['nullable', 'uuid'],
            'node' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{state: string, cluster: string|null, node: string|null, search: string|null} */
    public function filters(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? trim((string) $this->string($key)) : null;

        return ['state' => $text('state') ?? 'all', 'cluster' => $text('cluster'), 'node' => $text('node'), 'search' => $text('search')];
    }

    /**
     * The disks of the nodes the administrator may see that match, the worst first.
     *
     * @return Builder<NodeDisk>
     */
    public function disks(): Builder
    {
        $filters = $this->filters();
        $search = $filters['search'];

        return self::visible()
            ->when($filters['cluster'] !== null, fn (Builder $query) => $query->whereIn('node_id', Node::query()->inScope()
                ->whereIn('cluster_id', Cluster::query()->inScope()->where('uuid', $filters['cluster'])->select('id'))->select('id')))
            ->when($filters['node'] !== null, fn (Builder $query) => $query->whereIn('node_id', Node::query()->inScope()->where('uuid', $filters['node'])->select('id')))
            ->when($filters['state'] !== 'all', fn (Builder $query) => self::state($query, $filters['state']))
            ->when($search !== null, fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereRaw("model like ? escape '!'", [Like::contains((string) $search)])
                ->orWhereRaw("serial like ? escape '!'", [Like::contains((string) $search)])
                ->orWhereRaw("devpath like ? escape '!'", [Like::contains((string) $search)])))
            ->orderByRaw("case health when 'critical' then 0 when 'warning' then 1 else 2 end")
            ->orderBy('node_id')->orderBy('devpath')->orderBy('id');
    }

    /** @return array<string, int> how many disks each state has, without the other filters */
    public static function counts(): array
    {
        $counts = [];

        foreach (self::STATES as $state) {
            $counts[$state] = ($state === 'all' ? self::visible() : self::state(self::visible(), $state))->count();
        }

        return $counts;
    }

    /** @return Builder<NodeDisk> */
    private static function visible(): Builder
    {
        return NodeDisk::query()->inScope()->whereIn('node_id', Node::query()
            ->whereHas('cluster', fn (Builder $query) => $query->whereNull('deleted_at'))->select('id'));
    }

    /**
     * @param  Builder<NodeDisk>  $query
     * @return Builder<NodeDisk>
     */
    private static function state(Builder $query, string $state): Builder
    {
        return match ($state) {
            'attention' => $query->whereIn('health', [StorageHealth::Warning, StorageHealth::Critical]),
            'new' => $query->where('is_present', true)->where('appeared_at', '>', now()->subDays(NodeDisk::NEW_DAYS)),
            'missing' => $query->where('is_present', false),
            'unread' => $query->where('is_present', true)->where('smart_state', SmartState::Failed),
            default => $query,
        };
    }
}
