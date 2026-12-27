<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Models\Cluster;
use App\Models\Concerns\RespectsAccessScope;
use App\Models\Node;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The infrastructure one administrator reaches (docs/adr/0067 §2): the
 * effective nodes, and the clusters and locations that hold one of them or
 * are included themselves. Lists and figures shown to administrators go
 * through RespectsAccessScope::scopeInScope(); bound records outside it
 * answer 404 (EnsureResourceScope). Domain logic that allocates or protects
 * (VMIDs, addresses, firewall sets) never reads through it.
 */
final class AccessScope
{
    public const string LOCATION = 'location';

    public const string CLUSTER = 'cluster';

    public const string NODE = 'node';

    public const array TYPES = [self::LOCATION, self::CLUSTER, self::NODE];

    public const string INCLUDE = 'include';

    public const string EXCLUDE = 'exclude';

    private static ?self $current = null;

    /**
     * @param  list<int>  $nodes
     * @param  list<int>  $clusters
     * @param  list<int>  $locations
     */
    private function __construct(
        public readonly bool $unrestricted,
        public readonly array $nodes = [],
        public readonly array $clusters = [],
        public readonly array $locations = [],
    ) {}

    public static function everything(): self
    {
        return new self(true);
    }

    public static function for(User $user): self
    {
        if ($user->hasUnrestrictedScope()) {
            return self::everything();
        }

        $rows = DB::table('user_scopes')->where('user_id', $user->id)->get(['scope_type', 'scope_id', 'effect']);
        $pick = fn (string $effect, string $type): array => array_values(array_map('intval', $rows
            ->where('effect', $effect)->where('scope_type', $type)
            ->pluck('scope_id')->all()));

        $nodes = array_values(array_diff(
            self::nodesOf($pick(self::INCLUDE, self::LOCATION), $pick(self::INCLUDE, self::CLUSTER), $pick(self::INCLUDE, self::NODE)),
            self::nodesOf($pick(self::EXCLUDE, self::LOCATION), $pick(self::EXCLUDE, self::CLUSTER), $pick(self::EXCLUDE, self::NODE)),
        ));

        $clusters = array_values(array_diff(array_unique([
            ...Node::withTrashed()->whereIn('id', $nodes)->pluck('cluster_id')->map(fn ($id): int => (int) $id)->all(),
            ...$pick(self::INCLUDE, self::CLUSTER),
        ]), $pick(self::EXCLUDE, self::CLUSTER), Cluster::withTrashed()->whereIn('location_id', $pick(self::EXCLUDE, self::LOCATION))->pluck('id')->map(fn ($id): int => (int) $id)->all()));

        $locations = array_values(array_diff(array_unique([
            ...Cluster::withTrashed()->whereIn('id', $clusters)->pluck('location_id')->map(fn ($id): int => (int) $id)->all(),
            ...$pick(self::INCLUDE, self::LOCATION),
        ]), $pick(self::EXCLUDE, self::LOCATION)));

        sort($nodes);
        sort($clusters);
        sort($locations);

        return new self(false, $nodes, $clusters, $locations);
    }

    /**
     * The scope of the request being served: the signed-in administrator's
     * within admin routes, otherwise everything (queue workers, the
     * scheduler, the console, the billing API).
     */
    public static function current(): self
    {
        return self::$current ?? self::everything();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(self $scope, Closure $callback): mixed
    {
        $previous = self::$current;
        self::$current = $scope;

        try {
            return $callback();
        } finally {
            self::$current = $previous;
        }
    }

    public function hasNode(?int $id): bool
    {
        return $this->unrestricted || ($id !== null && in_array($id, $this->nodes, true));
    }

    public function hasCluster(?int $id): bool
    {
        return $this->unrestricted || ($id !== null && in_array($id, $this->clusters, true));
    }

    public function hasLocation(?int $id): bool
    {
        return $this->unrestricted || ($id !== null && in_array($id, $this->locations, true));
    }

    /**
     * Whether a record is in this scope; records of models the scope does
     * not cover (catalogue entries, settings) always are.
     */
    public function allows(Model $model): bool
    {
        if ($this->unrestricted || ! in_array(RespectsAccessScope::class, class_uses_recursive($model), true)) {
            return true;
        }

        // @phpstan-ignore method.notFound (inScope() comes from RespectsAccessScope, checked above)
        return $model->newQueryWithoutScopes()->whereKey($model->getKey())->inScope($this)->exists();
    }

    /**
     * A summary for the administrator's page.
     *
     * @return array{unrestricted: bool, nodes: int, clusters: int, locations: int}
     */
    public function summary(): array
    {
        return ['unrestricted' => $this->unrestricted, 'nodes' => count($this->nodes), 'clusters' => count($this->clusters), 'locations' => count($this->locations)];
    }

    /**
     * @param  list<int>  $locations
     * @param  list<int>  $clusters
     * @param  list<int>  $nodes
     * @return list<int>
     */
    private static function nodesOf(array $locations, array $clusters, array $nodes): array
    {
        if ($locations === [] && $clusters === [] && $nodes === []) {
            return [];
        }

        $ids = Node::withTrashed()
            ->where(fn ($query) => $query->whereIn('id', $nodes)
                ->orWhereIn('cluster_id', $clusters)
                ->orWhereIn('cluster_id', Cluster::withTrashed()->select('id')->whereIn('location_id', $locations)))
            ->pluck('id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}
