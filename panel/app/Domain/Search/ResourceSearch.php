<?php

declare(strict_types=1);

namespace App\Domain\Search;

use App\Models\AppRecipe;
use App\Models\Cluster;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\User;
use App\Support\Database\Like;

/** These lists share the admin route middleware. Keep model scopes and select only display fields. */
final class ResourceSearch
{
    private const NAME = "name like ? escape '!'";

    private const POOL = self::NAME." or network like ? escape '!' or exists
        (select 1 from ip_addresses where ip_pool_id = ip_pools.id and address like ? escape '!')";

    /** @return list<array{key:string,label:string,context:?string,rank:int}> */
    public function find(string $type, string $term): array
    {
        [$query, $predicate] = match ($type) {
            'cluster' => [Cluster::query()->inScope(), self::NAME],
            'node' => [Node::query()->inScope()->select(['node_context' => Cluster::query()->select('name')->whereColumn('clusters.id', 'nodes.cluster_id')]), self::NAME." or address like ? escape '!'"],
            'location' => [Location::query()->inScope(), self::NAME],
            'pool' => [IpPool::query()->inScope(), self::POOL],
            'package' => [Package::query(), self::NAME],
            'template' => [OsTemplate::query(), self::NAME." or distribution like ? escape '!' or version like ? escape '!'"],
            'app' => [AppRecipe::query()->whereNotNull('latest_version_id'), self::NAME." or slug like ? escape '!'"],
            'user' => [User::query(), self::NAME." or email like ? escape '!'"],
            default => throw new \InvalidArgumentException('Unknown search provider'),
        };

        $columns = match ($type) {
            'pool' => ['uuid', 'name', 'network'],
            'template' => ['uuid', 'name', 'distribution', 'version'],
            'app' => ['slug', 'name'],
            'node' => ['uuid', 'name', 'address'],
            default => ['uuid', 'name'],
        };
        $count = substr_count($predicate, '?');
        $escaped = Like::escape($term);
        $records = $query->toBase()->addSelect($columns)
            ->whereRaw('('.$predicate.')', array_fill(0, $count, Like::contains($term)))
            ->selectRaw('case when '.$predicate.' then 0 when '.$predicate.' then 1 else 2 end as search_rank', [
                ...array_fill(0, $count, $escaped), ...array_fill(0, $count, $escaped.'%'),
            ])
            ->orderBy('search_rank')->orderBy('name')->orderBy('id')->limit(4)->get();

        $items = [];
        foreach ($records as $record) {
            $items[] = [
                'key' => $record->uuid ?? $record->slug,
                'label' => $record->name,
                'context' => match ($type) {
                    'node' => implode(' · ', array_filter([$record->node_context, $record->address])),
                    'pool' => $record->network,
                    'template' => trim($record->distribution.' '.$record->version),
                    'app' => $record->slug,
                    default => null,
                },
                'rank' => (int) $record->search_rank,
            ];
        }

        return $items;
    }
}
