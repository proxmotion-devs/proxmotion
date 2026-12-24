<?php

declare(strict_types=1);

namespace App\Domain\Capacity;

use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\NodeStatus;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\PlacementGroup;
use App\Models\ProxmoxTemplate;
use App\Models\Storage;
use App\Provisioning\IpAllocator;
use App\Provisioning\Placement\NodePlacer;
use Illuminate\Database\Eloquent\Collection;

/**
 * How many more servers of a package can be sold (docs/adr/0094), by the
 * rules placement follows (NodePlacer): what is booked, over-commit, held
 * moves, maintenance, bridges, templates, placement groups and free
 * addresses. Everything is read once, so many packages cost no more queries
 * than one.
 *
 * It answers for one package at a time: the numbers of two packages share
 * the same free room and cannot be added up.
 */
final class SellableCapacity
{
    /** Shown for what sets no limit at all. */
    private const int UNLIMITED = 1_000_000;

    /** @var Collection<int, Node> */
    private Collection $nodes;

    /** @var array<int, array{cpu_cores: float|null, memory_mib: float|null, servers: int|null}> */
    private array $free = [];

    /** @var array<int, float> */
    private array $freeDisk = [];

    /** @var Collection<int, IpPool> */
    private Collection $pools;

    /** @var array<int, int> */
    private array $freeAddresses = [];

    /** @var Collection<int, OsTemplate> */
    private Collection $templates;

    public function __construct(NodePlacer $placer, IpAllocator $addresses)
    {
        $this->nodes = Node::query()->inScope()
            ->whereHas('cluster', fn ($query) => $query->where('is_active', true))
            ->with(['cluster.location', 'storages', 'bridges'])
            ->orderBy('name')
            ->get();
        $this->free = $placer->preloadNodeCapacities($this->nodes);
        $this->freeDisk = $placer->preloadStorageFreeMib($this->nodes);
        $this->pools = IpPool::query()->inScope()->where('is_active', true)->orderBy('id')->get();
        $this->freeAddresses = array_map(
            fn (array $summary): int => $summary['free'],
            $addresses->freeIpv4Summaries($this->pools, 0),
        );
        // Placement clones from a template of the cluster, so an OS template without one there does not count.
        $this->templates = OsTemplate::query()->where('is_active', true)
            ->with(['proxmoxTemplates.node.storages'])
            ->get();
    }

    /** @return Collection<int, Node> */
    public function nodes(): Collection
    {
        return $this->nodes;
    }

    /**
     * The nodes the package may be placed on in a location: those of its
     * placement groups there, or all of them when it names none anywhere.
     *
     * @return Collection<int, Node>
     */
    public function nodesFor(Package $package, Location $location): Collection
    {
        $groups = $this->groups($package, $location);

        return $this->nodes->filter(fn (Node $node) => $node->cluster->location_id === $location->id
            && ($groups === null || $groups->contains(fn (PlacementGroup $group) => $group->nodes->contains('id', $node->id))))->values();
    }

    /** What the node takes by itself, as if nothing else were sold. */
    public function onNode(Package $package, Node $node): SellableNode
    {
        $refusal = $this->refusal($package, $node);
        $disk = array_sum($this->diskUnits($package, $node));
        $addresses = $this->needsAddresses($package) ? array_sum($this->addressUnits($package, $node)) : null;
        $fits = [...$this->computeFits($package, $node), 'disk' => min(self::UNLIMITED, $disk), 'addresses' => $addresses];

        if ($refusal !== null) {
            return new SellableNode($node, 0, $refusal, $fits);
        }

        $known = array_filter($fits, fn (?int $value) => $value !== null);
        $count = min($known);

        return new SellableNode($node, $count, SellableLimit::from((string) array_search($count, $known, true)), $fits);
    }

    /**
     * What the nodes take together. Shared storages and IP pools are used up
     * by every node that reaches them; nodes with the fewest ways to go are
     * filled first, so the result never promises more than can be placed.
     *
     * @param  Collection<int, Node>  $nodes
     */
    public function together(Package $package, Collection $nodes): SellableTotal
    {
        $options = [];

        foreach ($nodes as $node) {
            if ($this->refusal($package, $node) !== null) {
                continue;
            }

            $options[] = [
                'node' => $node,
                'compute' => min(array_filter($this->computeFits($package, $node), fn (?int $value) => $value !== null) ?: [self::UNLIMITED]),
                'disk' => $this->diskUnits($package, $node),
                'addresses' => $this->needsAddresses($package) ? $this->addressUnits($package, $node) : null,
            ];
        }

        if ($options === []) {
            $first = $nodes->first();

            return new SellableTotal(0, $first === null ? SellableLimit::NoNodes : ($nodes->count() === 1 ? $this->refusal($package, $first) ?? SellableLimit::NoNodes : SellableLimit::NoNodes), []);
        }

        usort($options, fn (array $a, array $b) => [count($a['disk']) + count($a['addresses'] ?? []), $a['node']->id]
            <=> [count($b['disk']) + count($b['addresses'] ?? []), $b['node']->id]);

        /** @var array<string, int> $left units left of what nodes share */
        $left = [];
        /** @var array<string, int> $reach how many nodes use it */
        $reach = [];
        foreach ($options as $option) {
            foreach ([...$option['disk'], ...$option['addresses'] ?? []] as $key => $units) {
                $left[$key] = min($left[$key] ?? PHP_INT_MAX, $units);
                $reach[$key] = ($reach[$key] ?? 0) + 1;
            }
        }

        $perNode = [];
        $blocked = ['compute' => 0, 'disk' => 0, 'addresses' => 0];

        foreach ($options as $option) {
            $disk = array_sum(array_map(fn (string $key) => $left[$key], array_keys($option['disk'])));
            $addresses = $option['addresses'] === null ? PHP_INT_MAX : array_sum(array_map(fn (string $key) => $left[$key], array_keys($option['addresses'])));
            $take = min($option['compute'], $disk, $addresses);
            $perNode[$option['node']->id] = $take;

            // What only this node reaches first, so the others keep what they share.
            foreach ([$option['disk'], $option['addresses'] ?? []] as $units) {
                $keys = array_keys($units);
                usort($keys, fn (string $a, string $b) => $reach[$a] <=> $reach[$b]);
                self::use($left, $keys, $take);
            }

            $blocked[$take === $addresses ? 'addresses' : ($take === $disk ? 'disk' : 'compute')]++;
        }

        arsort($blocked);
        $most = array_key_first($blocked);
        $limit = match ($most) {
            'addresses' => SellableLimit::Addresses,
            'disk' => SellableLimit::Disk,
            default => $this->commonComputeLimit($package, array_column($options, 'node')),
        };

        return new SellableTotal(min(self::UNLIMITED, array_sum($perNode)), $limit, $perNode);
    }

    /** Why placement passes the node over whatever room it has. */
    private function refusal(Package $package, Node $node): ?SellableLimit
    {
        return match (true) {
            $node->status !== NodeStatus::Online => SellableLimit::Offline,
            $node->is_maintenance => SellableLimit::Maintenance,
            $node->cluster->guestFirewallProblem() !== null => SellableLimit::Firewall,
            $package->guest_type === GuestType::Lxc && ! $node->lxc_provisioning_enabled => SellableLimit::Lxc,
            $this->template($package, $node) === null => SellableLimit::Template,
            $this->poolsFor($package, $node) === [] => SellableLimit::Network,
            default => null,
        };
    }

    /** @return array{cpu: int|null, memory: int|null, slots: int|null} */
    private function computeFits(Package $package, Node $node): array
    {
        $free = $this->free[$node->id];

        return [
            'cpu' => $free['cpu_cores'] === null ? null : self::units($free['cpu_cores'], $package->cpu_cores),
            'memory' => $free['memory_mib'] === null ? null : self::units($free['memory_mib'], $package->memory_mib),
            'slots' => $free['servers'] === null ? null : max(0, $free['servers']),
        ];
    }

    /** @param list<Node> $nodes */
    private function commonComputeLimit(Package $package, array $nodes): SellableLimit
    {
        $counts = [];

        foreach ($nodes as $node) {
            $known = array_filter($this->computeFits($package, $node), fn (?int $value) => $value !== null);

            if ($known !== []) {
                $limit = (string) array_search(min($known), $known, true);
                $counts[$limit] = ($counts[$limit] ?? 0) + 1;
            }
        }

        arsort($counts);

        return SellableLimit::from((string) (array_key_first($counts) ?? 'memory'));
    }

    /**
     * Servers each storage of the node takes; a shared one has the same key on every node.
     *
     * @return array<string, int>
     */
    private function diskUnits(Package $package, Node $node): array
    {
        $groups = $this->groups($package, $node->cluster->location);
        $sharedOnly = $this->template($package, $node) === 'shared';
        $container = $package->guest_type === GuestType::Lxc;
        $units = [];

        foreach ($node->storages as $storage) {
            $allowed = $groups === null
                ? $storage->use_for_servers
                : $groups->contains(fn (PlacementGroup $group) => $group->allowsStorage($storage));

            if ($allowed && $storage->is_available && ($container ? in_array('rootdir', $storage->content, true) : $storage->supportsVmDisks()) && $storage->total_bytes !== null && (! $sharedOnly || $storage->is_shared)) {
                $units[self::storageKey($storage, $node)] = self::units($this->freeDisk[$storage->id] ?? 0.0, $package->disk_mib);
            }
        }

        return $units;
    }

    /** @return array<string, int> servers each IPv4 pool the node reaches has addresses for: one server takes all of its addresses from one pool */
    private function addressUnits(Package $package, Node $node): array
    {
        $units = [];

        foreach ($this->poolsFor($package, $node) as $pool) {
            $units["pool:{$pool->id}"] = intdiv($this->freeAddresses[$pool->id] ?? 0, max(1, $package->ipv4_count));
        }

        return $units;
    }

    private function needsAddresses(Package $package): bool
    {
        // IPv6 addresses are made when they are assigned; a pool of them does not run out.
        return $package->ipv4_count > 0;
    }

    /**
     * The pools a server of the package may get its primary network from on this node.
     *
     * @return list<IpPool>
     */
    private function poolsFor(Package $package, Node $node): array
    {
        $version = $package->ipv4_count > 0 ? IpVersion::V4 : IpVersion::V6;

        return array_values($this->pools->filter(fn (IpPool $pool) => $pool->location_id === $node->cluster->location_id
            && $pool->version === $version
            && $pool->network_model !== NetworkModel::Nat
            && $package->network_models->contains($pool->network_model)
            && $node->bridges->contains(fn ($bridge) => $bridge->is_active && $bridge->name === $pool->bridge))->all());
    }

    /** How the node gets an OS template the package may use: 'local', 'shared' (then only shared storage takes the disk) or not at all. */
    private function template(Package $package, Node $node): ?string
    {
        if ($package->guest_type === GuestType::Lxc) {
            return 'local';
        }

        $templates = $this->templates->filter(fn (OsTemplate $template) => $package->allowsOsTemplate($template))
            ->flatMap(fn (OsTemplate $template) => $template->proxmoxTemplates)
            ->filter(fn (ProxmoxTemplate $template) => $template->cluster_id === $node->cluster_id);

        return match (true) {
            $templates->contains(fn (ProxmoxTemplate $template) => $template->node_id === $node->id) => 'local',
            $templates->contains(fn (ProxmoxTemplate $template) => $template->onSharedStorage()) => 'shared',
            default => null,
        };
    }

    /**
     * The package's placement groups in the location; null when it names none
     * at all (any node), empty when it names only groups elsewhere.
     *
     * @return Collection<int, PlacementGroup>|null
     */
    private function groups(Package $package, Location $location): ?Collection
    {
        return $package->placementGroups->isEmpty()
            ? null
            : $package->placementGroups->where('location_id', $location->id)->values();
    }

    /**
     * @param  array<string, int>  $left
     * @param  list<string>  $keys
     */
    private static function use(array &$left, array $keys, int $take): void
    {
        foreach ($keys as $key) {
            $used = min($left[$key], $take);
            $left[$key] -= $used;
            $take -= $used;
        }
    }

    private static function storageKey(Storage $storage, Node $node): string
    {
        return $storage->is_shared ? "shared:{$node->cluster_id}:{$storage->name}" : "storage:{$storage->id}";
    }

    private static function units(float $free, int $each): int
    {
        return $each <= 0 ? self::UNLIMITED : max(0, (int) floor($free / $each));
    }
}
