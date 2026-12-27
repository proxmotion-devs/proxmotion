<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Networking\ProtectedAddresses;
use App\Domain\Networking\ReverseDns\ReverseDns;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\Server;
use App\Models\ServerMove;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\NetworkCards;
use App\Support\Network\Cidr;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Chooses IP pools for a new server and assigns free addresses to it.
 * assign() must run inside the provisioning transaction and lock.
 */
final class IpAllocator
{
    /**
     * Highest offset tried when picking the next IPv6 address of a pool.
     */
    private const MAX_IPV6_OFFSET = 65535;

    public function __construct(
        private readonly ProtectedAddresses $protected,
        private readonly ReverseDns $reverseDns,
    ) {}

    /**
     * The IPv4 pool with enough free addresses (or null when no IPv4 is needed).
     *
     * @throws ProvisioningException
     */
    public function ipv4Pool(Location $location, NetworkModel $model, int $count): ?IpPool
    {
        if ($count === 0) {
            return null;
        }

        $pool = $this->pools($location, $model, IpVersion::V4)
            ->first(fn (IpPool $pool) => $this->freeIpv4($pool)->count() >= $count);

        return $pool ?? throw ProvisioningException::noAddresses('IPv4');
    }

    /**
     * The IPv6 pool, or null when no IPv6 is needed or the location has no
     * active IPv6 pool for the network model: servers there get no IPv6
     * addresses. A pool that has run out still fails in assign().
     */
    public function ipv6Pool(Location $location, NetworkModel $model, int $count): ?IpPool
    {
        if ($count === 0) {
            return null;
        }

        return $this->pools($location, $model, IpVersion::V6)->first();
    }

    /**
     * Assign addresses to the server. Caller holds the allocation lock.
     *
     * @return list<IpAddress>
     *
     * @throws ProvisioningException
     */
    public function assign(Server|ServerMove $server, ?IpPool $ipv4Pool, int $ipv4Count, ?IpPool $ipv6Pool, int $ipv6Count, Server|string|null $compatibleWith = null): array
    {
        $assigned = [];

        if ($ipv4Pool !== null && $ipv4Count > 0) {
            $free = $this->freeIpv4($ipv4Pool, $compatibleWith)->orderBy('id')->limit($ipv4Count)->lockForUpdate()->get();

            if ($free->count() < $ipv4Count) {
                throw ProvisioningException::noAddresses('IPv4');
            }

            foreach ($free as $address) {
                $assigned[] = $this->give($address, $server);
            }
        }

        if ($ipv6Pool !== null) {
            for ($i = 0; $i < $ipv6Count; $i++) {
                $assigned[] = $this->give($this->nextIpv6($ipv6Pool), $server);
            }
        }

        return $assigned;
    }

    /**
     * One free address of the given version from the active pools of the
     * location and network model, locked for update: $address when given
     * (a free, unreserved address of one of those pools; an IPv6 address
     * inside a pool's network may be new), else the next free one. Caller
     * holds the allocation lock and assigns it. With $sameNetworkAs, only pools
     * on the same bridge and VLAN qualify (the VM's net0 stays as it is); with
     * $pool, only that one.
     *
     * @throws ProvisioningException
     */
    public function freeAddress(Location $location, NetworkModel $model, IpVersion $version, ?string $address = null, ?IpPool $sameNetworkAs = null, ?IpPool $pool = null, Server|string|null $compatibleWith = null): IpAddress
    {
        $pools = $this->sameNetworkPools($location, $model, $version, $sameNetworkAs)
            ->filter(fn (IpPool $candidate) => $pool === null || $candidate->id === $pool->id);
        $label = $version === IpVersion::V4 ? 'IPv4' : 'IPv6';

        if ($address === null) {
            foreach ($pools as $pool) {
                $free = $version === IpVersion::V4
                    ? $this->freeIpv4($pool, $compatibleWith)->orderBy('id')->lockForUpdate()->first()
                    : $this->nextIpv6OrNull($pool);

                if ($free !== null) {
                    return $free;
                }
            }

            throw ProvisioningException::noAddresses($label);
        }

        foreach ($pools as $pool) {
            if (! Cidr::parse($pool->network)->contains($address) || isset($this->protected->for($pool)[$address])) {
                continue;
            }

            $existing = IpAddress::query()->where('ip_pool_id', $pool->id)->where('address', $address)->lockForUpdate()->first();

            if ($existing === null && $version === IpVersion::V6) {
                if (IpAddress::query()->where('address', $address)->exists()) {
                    continue;
                }

                return $pool->addresses()->create(['address' => $address]);
            }

            if ($existing !== null && $existing->server_id === null && $existing->server_move_id === null && ! $existing->is_reserved) {
                return $existing;
            }
        }

        throw new ProvisioningException(':address is not a free address of the pools this server can use.', ['address' => $address]);
    }

    /**
     * The active pools of the location, network model and version a server
     * may take addresses from, optionally only those on the bridge and VLAN
     * of $sameNetworkAs.
     *
     * @return Collection<int, IpPool>
     */
    public function sameNetworkPools(Location $location, NetworkModel $model, IpVersion $version, ?IpPool $sameNetworkAs = null): Collection
    {
        return $this->pools($location, $model, $version)->filter(fn (IpPool $pool) => $sameNetworkAs === null
            || ($pool->bridge === $sameNetworkAs->bridge && $pool->vlan_tag === $sameNetworkAs->vlan_tag))->values();
    }

    public function freeIpv4Count(IpPool $pool, ?Server $compatibleWith = null): int
    {
        return $this->freeIpv4($pool, $compatibleWith)->count();
    }

    public function freeIpv6CountUpTo(IpPool $pool, int $limit): int
    {
        $protected = $this->protected->for($pool);
        $taken = $pool->addresses()->get(['address', 'server_id', 'server_move_id', 'is_reserved'])->keyBy('address');
        $free = $taken->filter(fn (IpAddress $address) => $address->server_id === null && $address->server_move_id === null
            && ! $address->is_reserved && ! isset($protected[$address->address]))->count();
        $cidr = Cidr::parse($pool->network);

        $lastOffset = $this->lastIpv6Offset($cidr);

        for ($offset = 2; $free < $limit && $offset <= $lastOffset; $offset++) {
            $candidate = $cidr->address($offset);

            if (! isset($protected[$candidate]) && ! $taken->has($candidate)) {
                $free++;
            }
        }

        return min($limit, $free);
    }

    /**
     * Whether a server of this location and network model may take IPv4
     * addresses from the pool (an active IPv4 pool of the same location and model).
     */
    public function usableIpv4Pool(IpPool $pool, Location $location, NetworkModel $model): bool
    {
        return $this->pools($location, $model, IpVersion::V4)->contains('id', $pool->id);
    }

    /**
     * A free, unreserved IPv4 address of this pool, locked for update. Caller
     * holds the allocation lock and assigns it.
     *
     * @throws ProvisioningException
     */
    public function freeIpv4Of(IpPool $pool, string $address): IpAddress
    {
        return $this->freeIpv4($pool)->where('address', $address)->lockForUpdate()->first()
            ?? throw new ProvisioningException(':address is not a free address of the pool :pool.', ['address' => $address, 'pool' => $pool->name]);
    }

    /**
     * The free IPv4 addresses of a pool in allocation order, for choosing them by hand.
     *
     * @return list<string>
     */
    public function freeIpv4Addresses(IpPool $pool, int $limit): array
    {
        return array_values($this->freeIpv4($pool)->orderBy('id')->limit($limit)->pluck('address')->map(fn ($address) => (string) $address)->all());
    }

    /**
     * Free counts and sample addresses for several IPv4 pools using a single node-address lookup.
     *
     * @param  iterable<int, IpPool>  $pools
     * @return array<int, array{free: int, addresses: list<string>}> keyed by pool id
     */
    public function freeIpv4Summaries(iterable $pools, int $limit): array
    {
        $poolList = [];
        $locationIds = [];

        foreach ($pools as $pool) {
            if ($pool->version === IpVersion::V4) {
                $poolList[] = $pool;
                $locationIds[] = $pool->location_id;
            }
        }

        if ($poolList === []) {
            return [];
        }

        $nodeAddresses = $this->protected->nodeAddressesByLocation($locationIds);
        $summaries = [];
        $never = [];

        foreach ($poolList as $pool) {
            $excluded = [];

            if ($pool->gateway !== null) {
                $excluded[$pool->gateway] = true;
            }

            $network = Cidr::parse($pool->network);

            if ($network->prefix < 31) {
                $first = (int) ip2long($network->address);
                $excluded[$network->address] = true;
                $excluded[(string) long2ip($first + 2 ** (32 - $network->prefix) - 1)] = true;
            }

            foreach ($nodeAddresses[$pool->location_id] ?? [] as $address) {
                $excluded[$address] = true;
            }

            if ($limit === 0) {
                $never[$pool->id] = $excluded;

                continue;
            }

            $base = $pool->addresses()
                ->whereNull('server_id')
                ->whereNull('server_move_id')
                ->where('is_reserved', false)
                ->when($excluded !== [], fn (Builder $query) => $query->whereNotIn('address', array_keys($excluded)));

            $addresses = array_values((clone $base)->orderBy('id')->limit($limit)->pluck('address')->map(fn ($address) => (string) $address)->all());
            $free = count($addresses) < $limit ? count($addresses) : $base->count();

            $summaries[$pool->id] = ['free' => $free, 'addresses' => $addresses];
        }

        return $limit === 0 ? $this->freeIpv4Counts($never) : $summaries;
    }

    /**
     * Two queries for any number of pools, for reports over all of them.
     *
     * @param  array<int, array<string, true>>  $excluded  by pool id, the addresses never handed out
     * @return array<int, array{free: int, addresses: list<string>}>
     */
    private function freeIpv4Counts(array $excluded): array
    {
        $free = IpAddress::query()->whereIn('ip_pool_id', array_keys($excluded))
            ->whereNull('server_id')->whereNull('server_move_id')->where('is_reserved', false);
        $counts = (clone $free)->toBase()->groupBy('ip_pool_id')->selectRaw('ip_pool_id, count(*) as free')->pluck('free', 'ip_pool_id');
        $addresses = array_keys(array_merge(...array_values($excluded)));
        $wrong = [];

        foreach ($addresses === [] ? [] : $free->whereIn('address', $addresses)->toBase()->get(['ip_pool_id', 'address']) as $row) {
            if (isset($excluded[(int) $row->ip_pool_id][(string) $row->address])) {
                $wrong[(int) $row->ip_pool_id] = ($wrong[(int) $row->ip_pool_id] ?? 0) + 1;
            }
        }

        $summaries = [];

        foreach (array_keys($excluded) as $pool) {
            $summaries[$pool] = ['free' => (int) ($counts[$pool] ?? 0) - ($wrong[$pool] ?? 0), 'addresses' => []];
        }

        return $summaries;
    }

    public function release(Server $server): void
    {
        $this->reverseDns->release($server);
        $server->ipAddresses()->update(['server_id' => null, 'is_primary' => false, 'assigned_at' => null]);
    }

    /**
     * Addresses to give up when the server keeps only $keep of this version:
     * the newest ones. The primary address (the first of its version, the one
     * cloud-init configures) always stays.
     *
     * @param  list<int>  $except  addresses left out (already being released)
     * @return EloquentCollection<int, IpAddress>
     */
    public function surplus(Server $server, IpVersion $version, int $keep, array $except = []): EloquentCollection
    {
        // The primary first, then the oldest by assignment: an address with a
        // lower id may have been assigned later (a reused one).
        $addresses = $server->ipAddresses()
            ->reorder()
            ->whereHas('pool', fn ($query) => $query->where('version', $version))
            ->whereNotIn('id', $except)
            ->orderByDesc('is_primary')
            ->orderBy('assigned_at')
            ->orderBy('id')
            ->get();

        return $addresses->slice(max(1, $keep))->values();
    }

    /**
     * Release some of a server's addresses (and their PTRs).
     *
     * @param  EloquentCollection<int, IpAddress>  $addresses
     */
    public function releaseAddresses(EloquentCollection $addresses): void
    {
        foreach ($addresses as $address) {
            $this->reverseDns->releaseAddress($address);
            $address->forceFill(['server_id' => null, 'is_primary' => false, 'assigned_at' => null])->save();
        }
    }

    /**
     * @return Collection<int, IpPool>
     */
    private function pools(Location $location, NetworkModel $model, IpVersion $version): Collection
    {
        return $location->ipPools()
            ->where('is_active', true)
            ->where('network_model', $model)
            ->where('version', $version)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Builder<IpAddress>
     */
    private function freeIpv4(IpPool $pool, Server|string|null $compatibleWith = null): Builder
    {
        $compatibleMac = $compatibleWith instanceof Server ? ($compatibleWith->mac_address ?? '') : $compatibleWith;

        return IpAddress::query()
            ->where('ip_pool_id', $pool->id)
            ->when($compatibleMac !== null && $pool->network_model === NetworkModel::Routed, fn ($query) => $query
                ->where(fn ($mac) => $mac->whereNull('mac_address')
                    ->orWhereRaw('LOWER(mac_address) = ?', [strtolower((string) $compatibleMac)])))
            ->whereNull('server_id')
            // Held for a server moving here from another location (docs/adr/0037 §3).
            ->whereNull('server_move_id')
            ->where('is_reserved', false)
            // Defence in depth: never hand out the gateway or a node's own IP,
            // even if it ended up unreserved in the pool.
            ->whereNotIn('address', array_keys($this->protected->for($pool)));
    }

    /**
     * A free (or newly created) IPv6 address from the pool, skipping the gateway.
     *
     * @throws ProvisioningException
     */
    private function nextIpv6(IpPool $pool): IpAddress
    {
        $protected = $this->protected->for($pool);

        $existing = IpAddress::query()->where('ip_pool_id', $pool->id)->whereNull('server_id')->whereNull('server_move_id')->where('is_reserved', false)
            ->whereNotIn('address', array_keys($protected))->orderBy('id')->lockForUpdate()->first();

        if ($existing !== null) {
            return $existing;
        }

        $cidr = Cidr::parse($pool->network);
        $taken = IpAddress::query()
            ->whereHas('pool', fn ($query) => $query->where('version', IpVersion::V6))
            ->pluck('address')
            ->flip();

        $lastOffset = $this->lastIpv6Offset($cidr);

        for ($offset = 2; $offset <= $lastOffset; $offset++) {
            $candidate = $cidr->address($offset);

            if (! isset($protected[$candidate]) && ! $taken->has($candidate)) {
                return $pool->addresses()->create(['address' => $candidate]);
            }
        }

        throw ProvisioningException::noAddresses('IPv6');
    }

    private function lastIpv6Offset(Cidr $cidr): int
    {
        return min(self::MAX_IPV6_OFFSET, (1 << min(16, 128 - $cidr->prefix)) - 1);
    }

    private function nextIpv6OrNull(IpPool $pool): ?IpAddress
    {
        try {
            return $this->nextIpv6($pool);
        } catch (ProvisioningException) {
            return null;
        }
    }

    /**
     * Assign the address to a server, or hold it for a move to another
     * location until the move is recorded (docs/adr/0037 §3).
     */
    private function give(IpAddress $address, Server|ServerMove $holder): IpAddress
    {
        if ($holder instanceof ServerMove) {
            $address->forceFill(['server_move_id' => $holder->id])->save();

            return $address;
        }

        // The first address of a version a server gets is its primary (docs/adr/0011):
        // without the flag, a later address with a lower id (a reused one) would
        // sort first and pass for the primary.
        $version = $address->pool()->value('version');
        $hasPrimary = IpAddress::query()
            ->where('server_id', $holder->id)
            ->where('is_primary', true)
            ->whereHas('pool', fn ($query) => $query->where('version', $version))
            ->exists();

        $address->forceFill(['server_id' => $holder->id, 'is_primary' => ! $hasPrimary, 'assigned_at' => now()])->save();

        return $address;
    }

    /**
     * Hand a moved server the addresses its move held (docs/adr/0037 §3): the
     * first of each version becomes the primary and takes the PTR the old
     * primary of that version had; the old addresses are released, with their
     * PTRs. Caller holds the allocation lock of the target location.
     */
    public function switchToMoveAddresses(ServerMove $move, Server $server): void
    {
        $old = $server->ipAddresses()->with('pool')->get();
        $new = $move->reservedAddresses()->with('pool')->get();

        if ($new->isEmpty() && $old->isNotEmpty()) {
            throw new ProvisioningException('The move has no reserved target addresses to assign to the server.');
        }

        $oldPrimaries = $old->groupBy(fn (IpAddress $address) => $address->pool->version->value)->map(fn ($addresses) => $addresses->first());
        $taken = [];

        foreach ($new as $address) {
            $version = $address->pool->version->value;
            $primary = ! isset($taken[$version]);
            $taken[$version] = true;

            $address->forceFill([
                'server_id' => $server->id,
                'server_move_id' => null,
                'is_primary' => $primary,
                'assigned_at' => now(),
            ])->save();

            $ptr = $oldPrimaries->get($version)?->ptr;

            if ($primary && $ptr !== null) {
                $this->reverseDns->setGenerated($address, $ptr);
            }
        }

        $this->releaseAddresses($old);
        // Target pools may consolidate the old cards; retain the primary identity unless they require a vMAC.
        $targetPrimary = $server->ipAddresses()->with('pool')->first();
        $server->forceFill(['network_cards' => null, 'mac_address' => $targetPrimary->mac_address ?? $server->mac_address])->save();
        (new NetworkCards)->reserve($server);
    }
}
