<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Server;
use App\Provisioning\Exceptions\ProvisioningException;

/** Stable network identities, independent of a clone's or snapshot's configuration (ADR 0076). */
final class NetworkCards
{
    public const MAX_CARDS = 4;

    public static function key(IpPool $pool): string
    {
        return $pool->bridge.'|'.($pool->vlan_tag ?? '');
    }

    /**
     * @param  list<int>  $except  addresses being released, still reserved until the firewall is updated
     * @return array<int, array{bridge: string, vlan_tag: int|null, mac: string|null, addresses: list<IpAddress>}>
     */
    public function cards(Server $server, array $except = []): array
    {
        $addresses = $server->ipAddresses()->with('pool')->whereNotIn('id', $except)->get();
        $primary = $addresses->first(fn (IpAddress $ip) => $ip->pool->version === IpVersion::V4) ?? $addresses->first();
        if ($primary === null) {
            return [];
        }

        $groups = $addresses->groupBy(fn (IpAddress $ip) => self::key($ip->pool));
        if ($groups->count() > self::MAX_CARDS) {
            throw new ProvisioningException('A server can have at most :count network cards.', ['count' => (string) self::MAX_CARDS]);
        }

        $stored = $server->network_cards ?? [];
        $byNetwork = [];
        foreach ($stored as $index => $card) {
            $byNetwork[$card['bridge'].'|'.($card['vlan_tag'] ?? '')] = (int) $index;
        }
        $primaryKey = self::key($primary->pool);
        // Swap identities, not MACs, when an administrator promotes another network.
        $oldPrimaryIndex = $byNetwork[$primaryKey] ?? null;
        $indices = [];
        $indices[$primaryKey] = 0;
        foreach ($groups as $key => $group) {
            if ($key !== $primaryKey && isset($byNetwork[$key]) && $byNetwork[$key] !== 0) {
                $indices[$key] = $byNetwork[$key];
            }
        }
        foreach ($groups as $key => $group) {
            if ($key !== $primaryKey && ($byNetwork[$key] ?? null) === 0) {
                $free = array_values(array_diff(range(1, self::MAX_CARDS - 1), $indices));
                $indices[$key] = $oldPrimaryIndex ?? $free[0];
            }
        }
        foreach ($groups as $key => $group) {
            if (! isset($indices[$key])) {
                $free = array_values(array_diff(range(1, self::MAX_CARDS - 1), $indices));
                $indices[$key] = $free[0];
            }
        }

        $cards = [];
        foreach ($groups as $key => $group) {
            $first = $group->firstOrFail();
            $old = isset($byNetwork[$key]) ? $stored[$byNetwork[$key]] : null;
            $mac = $old['mac'] ?? ($indices[$key] === 0 && $stored === [] ? $server->mac_address : null) ?? $first->mac_address
                ?? ($old === null ? $this->replacedMac($stored[$indices[$key]] ?? null, $groups->keys()->all(), $addresses->modelKeys()) : null);
            foreach ($group as $ip) {
                if ($ip->mac_address !== null && ($mac === null || strcasecmp($ip->mac_address, $mac) !== 0)) {
                    throw new ProvisioningException(':address needs its own MAC address; reinstall the server with it instead.', ['address' => $ip->address]);
                }
            }
            $cards[$indices[$key]] = ['bridge' => $first->pool->bridge, 'vlan_tag' => $first->pool->vlan_tag, 'mac' => $mac, 'addresses' => array_values($group->all())];
        }
        ksort($cards);

        return $cards;
    }

    /**
     * The MAC address a card keeps when its network changed under it: the
     * bridge or VLAN tag of the pool was edited, or its last address was
     * replaced by one of another network. A new MAC would leave the guest's
     * own network configuration without its interface. Not when the stored
     * card moved to another index, and never the vMAC of an address the
     * server no longer has.
     *
     * @param  array{bridge: string, vlan_tag: int|null, mac: string|null}|null  $card
     * @param  array<int, int|string>  $networks
     * @param  array<int, int|string>  $addressIds
     */
    private function replacedMac(?array $card, array $networks, array $addressIds): ?string
    {
        $mac = $card['mac'] ?? null;

        if ($card === null || $mac === null || in_array($card['bridge'].'|'.($card['vlan_tag'] ?? ''), $networks, true)) {
            return null;
        }

        $foreign = IpAddress::query()
            ->whereIn('mac_address', [strtolower($mac), strtoupper($mac)])
            ->whereNotIn('id', $addressIds)
            ->exists();

        return $foreign ? null : $mac;
    }

    /**
     * Caller holds the location lock and transaction.
     *
     * @param  list<int>  $except
     */
    public function reserve(Server $server, array $except = []): void
    {
        $cards = $this->cards($server, $except);
        foreach ($cards as $card) {
            if ($server->guest_type === GuestType::Lxc && count($card['addresses']) !== 1) {
                throw new ProvisioningException('LXC requires one IPv4 address per network card.');
            }
            if (! $server->node->bridges()->where('name', $card['bridge'])->where('is_active', true)->exists()) {
                throw new ProvisioningException('The server node has no bridge :bridge.', ['bridge' => $card['bridge']]);
            }
        }
        $this->save($server, $cards);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<int>  $except
     */
    public function recordMacs(Server $server, array $config, array $except = []): void
    {
        $cards = $this->cards($server, $except);
        $network = new NetworkConfig;
        foreach ($cards as $index => &$card) {
            $card['mac'] ??= $network->macAddress(['net0' => $config['net'.$index] ?? null]);
        }
        unset($card);
        $this->save($server, $cards);
        $server->forceFill(['mac_address' => $cards[0]['mac'] ?? $server->mac_address])->save();
    }

    /** @param array<int, array{bridge: string, vlan_tag: int|null, mac: string|null, addresses: list<IpAddress>}> $cards */
    private function save(Server $server, array $cards): void
    {
        $stored = [];
        foreach ($cards as $index => $card) {
            unset($card['addresses']);
            $stored[$index] = $card;
        }
        $server->forceFill(['network_cards' => $stored])->save();
    }
}
