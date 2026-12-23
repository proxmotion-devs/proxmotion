<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\ServerOrigin;
use App\Models\IpAddress;
use App\Models\NetworkBridge;
use App\Models\Server;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;
use App\Support\Network\Cidr;

/**
 * Builds the Proxmox network and cloud-init settings of a server from its
 * assigned addresses.
 *
 * Limitation: Proxmox's built-in cloud-init configures one IPv4 and one IPv6
 * address per interface. Additional addresses are assigned and allowed by the
 * anti-spoofing filter; the address guest script configures them by MAC (ADR 0076).
 */
final class NetworkConfig
{
    /** Only the untagged network of a VLAN-aware bridge (docs/adr/0076): the guest cannot add tags of its own. */
    public const string CLOSED_TRUNK = 'trunks=1';

    /**
     * @param  string|array<string, mixed>|null  $currentNet0  the VM's current net0, to keep its MAC address
     * @return array<string, string>
     */
    public function proxmoxParams(Server $server, string|array|null $currentNet0 = null): array
    {
        $addresses = $server->ipAddresses()->with('pool')->orderBy('id')->get();

        $current = is_array($currentNet0) ? $currentNet0 : ['net0' => $currentNet0];
        $params = $this->interfaces($server, $current);
        $card0 = (new NetworkCards)->cards($server)[0]['addresses'] ?? [];
        $ipv4 = collect($card0)->first(fn (IpAddress $ip) => $ip->pool->version === IpVersion::V4);
        $ipv6 = collect($card0)->first(fn (IpAddress $ip) => $ip->pool->version === IpVersion::V6);

        $ipconfig = [];

        if ($ipv4 !== null) {
            // Routed (failover) IPs are single /32 addresses with an on-link gateway.
            $prefix = $server->network_model === NetworkModel::Routed ? 32 : Cidr::parse($ipv4->pool->network)->prefix;
            $ipconfig[] = "ip={$ipv4->address}/{$prefix}";

            if ($ipv4->pool->gateway !== null) {
                $ipconfig[] = "gw={$ipv4->pool->gateway}";
            }
        }

        if ($ipv6 !== null) {
            $ipconfig[] = "ip6={$ipv6->address}/".Cidr::parse($ipv6->pool->network)->prefix;

            if ($ipv6->pool->gateway !== null) {
                $ipconfig[] = "gw6={$ipv6->pool->gateway}";
            }
        }

        if ($ipconfig !== []) {
            $params['ipconfig0'] = implode(',', $ipconfig);
        }

        $nameservers = $addresses->flatMap(fn (IpAddress $address) => $address->pool->nameservers ?? [])->unique()->values();

        if ($nameservers->isNotEmpty()) {
            $params['nameserver'] = $nameservers->implode(' ');
        }

        return $params;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  list<int>  $except
     * @return array<string, string>
     */
    public function interfaces(Server $server, array $current = [], array $except = []): array
    {
        $params = [];
        foreach ((new NetworkCards)->cards($server, $except) as $index => $card) {
            $key = 'net'.$index;
            $keepCurrent = $card['mac'] !== null || ($index === 0 && ($server->network_cards === null || $server->provisioned_at === null));
            $params[$key] = $this->net0($server, $card['addresses'][0], $keepCurrent && is_string($current[$key] ?? null) ? $current[$key] : null, $card['mac']);
        }

        return $params;
    }

    /** LXC names match their stable card indices; only the primary routes by default.
     * @param  array<string, mixed>  $current
     * @return array<string, string>
     */
    public function containerInterfaces(Server $server, array $current = []): array
    {
        $result = [];
        $interfaces = $this->interfaces($server, $current);
        $config = $this->proxmoxParams($server, $current);
        foreach ((new NetworkCards)->cards($server) as $index => $card) {
            $key = 'net'.$index;
            $parts = explode(',', $interfaces[$key]);
            $model = array_shift($parts);
            if (str_contains((string) $model, '=')) {
                $parts[] = 'hwaddr='.explode('=', (string) $model, 2)[1];
            }
            $ip = $index === 0 ? ($config['ipconfig0'] ?? '') : '';
            if ($index !== 0) {
                foreach ($card['addresses'] as $address) {
                    $name = $address->pool->version === IpVersion::V4 ? 'ip' : 'ip6';
                    $prefix = $server->network_model === NetworkModel::Routed && $name === 'ip' ? 32 : Cidr::parse($address->pool->network)->prefix;
                    $parts[] = $name.'='.$address->address.'/'.$prefix;
                }
            }
            $result[$key] = implode(',', ['name=eth'.$index, ...$parts, ...($ip === '' ? [] : [$ip])]);
        }

        return $result;
    }

    /**
     * Configure cards without touching cloud-init identity.
     *
     * @param  list<int>  $except
     * @param  bool  $replaceAll  after a move to another location, where no old card fits
     */
    public function applyCards(Server $server, QemuResource $guest, array $except = [], bool $replaceAll = false): void
    {
        $current = $guest->config($server->vmid) ?? [];
        if (! $replaceAll) {
            (new NetworkCards)->avoidForeign($server, $current, $except);
        }
        $params = $this->interfaces($server, $current, $except);
        $delete = self::obsolete($current, $params, $replaceAll && $params !== [] ? [] : (new NetworkCards)->foreign($server, $current, $except));
        if ($params === [] && $delete === []) {
            return;
        }
        (new NetworkCards)->remember($server, $current, $delete);
        $guest->updateConfig($server->vmid, $params, $delete);
        (new NetworkCards)->recordMacs($server, $guest->config($server->vmid) ?? [], $except);
        $pending = array_filter(array_keys($guest->pendingChanges($server->vmid)), fn (string $key) => preg_match('/^net[0-9]+$/', $key) === 1);
        if ($pending !== []) {
            $server->forceFill(['reboot_required' => true, 'guest_refresh_pending' => true])->save();
        }
    }

    /**
     * The cards of the VM that the server no longer has.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $params
     * @param  list<int>  $foreign  see NetworkCards::foreign()
     * @return list<string>
     */
    public static function obsolete(array $current, array $params, array $foreign): array
    {
        return array_values(array_filter(array_keys($current), fn (string $key) => preg_match('/^net([0-9]+)$/', $key, $match) === 1
            && ! isset($params[$key]) && ! in_array((int) $match[1], $foreign, true)));
    }

    /**
     * Exactly one anti-spoofing set per card, including its own link-local address.
     *
     * @param  list<int>  $except
     */
    public function applyAntiSpoofing(Server $server, QemuResource|LxcResource $guest, array $except = []): void
    {
        $cards = (new NetworkCards)->cards($server, $except);
        $active = [];
        foreach ($cards as $index => $card) {
            $active[] = 'ipfilter-net'.$index;
            $keep = array_map(fn (IpAddress $ip) => $ip->address, $card['addresses']);
            $link = self::linkLocalAddress($card['mac']);
            if ($link !== null) {
                $keep[] = $link;
            }
            $guest->enableAntiSpoofing($server->vmid, $keep, $index);
            $guest->pruneAntiSpoofing($server->vmid, $keep, $index);
        }
        $foreign = $cards !== [] && $server->origin === ServerOrigin::Provisioned ? []
            : (new NetworkCards)->foreign($server, $guest->config($server->vmid) ?? [], $except);
        foreach ($guest->ipsetNames($server->vmid) as $name) {
            if (preg_match('/^ipfilter-net([0-9]+)$/', $name, $match) === 1 && ! in_array($name, $active, true) && ! in_array((int) $match[1], $foreign, true)) {
                $guest->pruneAntiSpoofing($server->vmid, [], (int) $match[1]);
            }
        }
    }

    /**
     * Every address the server may use (for the anti-spoofing IP set).
     *
     * @return list<string>
     */
    public function allowedAddresses(Server $server): array
    {
        $addresses = [];

        foreach ($server->ipAddresses()->orderBy('id')->get() as $address) {
            $addresses[] = $address->address;
        }

        return $addresses;
    }

    /**
     * The entries of the anti-spoofing IP set: the server's addresses and the
     * IPv6 link-local address of its MAC. Proxmox's iptables firewall allows
     * that link-local address by itself; its nftables firewall
     * (proxmox-firewall) does not, and drops everything but NDP the guest
     * sends from it (PVE 9.3.1, 2026-12-09).
     *
     * @return list<string>
     */
    public function antiSpoofingAddresses(Server $server): array
    {
        $linkLocal = self::linkLocalAddress($server->mac_address);

        return $linkLocal === null ? $this->allowedAddresses($server) : [...$this->allowedAddresses($server), $linkLocal];
    }

    /**
     * The IPv6 link-local address (EUI-64) of a MAC, e.g. "bc:24:11:f4:c9:b0"
     * gives "fe80::be24:11ff:fef4:c9b0"; null for anything else.
     */
    public static function linkLocalAddress(?string $mac): ?string
    {
        if ($mac === null || preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/i', $mac) !== 1) {
            return null;
        }

        $bytes = array_map('hexdec', explode(':', strtolower($mac)));
        $bytes[0] ^= 0x02;
        $eui = [$bytes[0], $bytes[1], $bytes[2], 0xFF, 0xFE, $bytes[3], $bytes[4], $bytes[5]];
        $packed = pack('C*', 0xFE, 0x80, 0, 0, 0, 0, 0, 0, ...$eui);

        return (string) inet_ntop($packed);
    }

    private function net0(Server $server, IpAddress $primary, ?string $currentNet0, ?string $storedMac = null): string
    {
        $model = 'virtio';
        $modelFound = false;
        $currentMac = null;
        $preserved = [];
        $managedKeys = ['bridge', 'firewall', 'tag', 'rate', 'macaddr', 'trunks', 'model'];
        $nonModelKeys = [...$managedKeys, 'name', 'hwaddr', 'ip', 'gw', 'ip6', 'gw6', 'mtu', 'queues', 'link_down'];

        if ($currentNet0 !== null && $currentNet0 !== '') {
            foreach (explode(',', $currentNet0) as $segment) {
                $segment = trim($segment);

                if ($segment === '') {
                    continue;
                }

                if (! $modelFound && preg_match('/\A([A-Za-z0-9_-]+)=([0-9A-Fa-f]{2}(?::[0-9A-Fa-f]{2}){5})\z/', $segment, $match) === 1
                    && ! in_array(strtolower($match[1]), $nonModelKeys, true)) {
                    $model = $match[1];
                    $modelFound = true;
                    $currentMac = $match[2];

                    continue;
                }

                $key = strstr($segment, '=', true);

                if ($key === false) {
                    if (! $modelFound && preg_match('/\A[A-Za-z0-9_-]+\z/', $segment) === 1 && ! in_array(strtolower($segment), $nonModelKeys, true)) {
                        $model = $segment;
                        $modelFound = true;
                    }

                    continue;
                }

                $lowerKey = strtolower($key);

                if (in_array($lowerKey, $managedKeys, true)) {
                    $value = substr($segment, strlen($key) + 1);

                    if ($lowerKey === 'macaddr' && $currentMac === null && preg_match('/\A[0-9A-Fa-f]{2}(?::[0-9A-Fa-f]{2}){5}\z/', $value) === 1) {
                        $currentMac = $value;
                    } elseif ($lowerKey === 'model' && ! $modelFound && preg_match('/\A[A-Za-z0-9_-]+\z/', $value) === 1) {
                        $model = $value;
                        $modelFound = true;
                    }

                    continue;
                }

                // Drop any duplicate <model>=<mac> segments when the model was already matched.
                if (preg_match('/\A[0-9A-Fa-f]{2}(?::[0-9A-Fa-f]{2}){5}\z/', substr($segment, strlen($key) + 1)) === 1
                    && ! in_array($lowerKey, $nonModelKeys, true)) {
                    continue;
                }

                $preserved[] = $segment;
            }
        }

        // A provider-issued virtual MAC (failover IPs) wins; otherwise keep the
        // VM's MAC so re-running provisioning doesn't change it.
        $mac = $storedMac ?? $primary->mac_address ?? $currentMac ?? $this->macOf($currentNet0);
        if ($mac !== null && $currentMac !== null && strcasecmp($mac, $currentMac) === 0) {
            $mac = $currentMac;
        }
        $parts = [$mac !== null ? "{$model}={$mac}" : $model, "bridge={$primary->pool->bridge}", 'firewall=1'];

        if ($primary->pool->vlan_tag !== null) {
            $parts[] = "tag={$primary->pool->vlan_tag}";
        } elseif (NetworkBridge::needsClosedTrunk($server->node_id, $primary->pool->bridge)) {
            $parts[] = self::CLOSED_TRUNK;
        }

        $speed = $server->effectivePortSpeed();

        if ($speed !== null) {
            $parts[] = 'rate='.self::rate($speed);
        }

        return implode(',', [...$parts, ...$preserved]);
    }

    /** A speed in Mbps as Proxmox's `rate`, which is in MB/s. */
    public static function rate(int $mbps): string
    {
        return rtrim(rtrim(number_format($mbps / 8, 3, '.', ''), '0'), '.');
    }

    /**
     * The MAC address of net0 in a VM configuration, lower case, or null.
     *
     * @param  array<string, mixed>  $config
     */
    public function macAddress(array $config): ?string
    {
        $mac = $this->macOf(is_string($config['net0'] ?? null) ? $config['net0'] : null);

        return $mac === null ? null : strtolower($mac);
    }

    /**
     * "virtio=BC:24:11:AA:BB:CC,bridge=vmbr0" or "name=eth0,hwaddr=BC:24:11:AA:BB:CC,bridge=vmbr0" → "BC:24:11:AA:BB:CC"
     */
    private function macOf(?string $net0): ?string
    {
        if ($net0 === null || $net0 === '') {
            return null;
        }

        foreach (explode(',', $net0) as $segment) {
            $segment = trim($segment);

            if (preg_match('/\A(?:hwaddr|macaddr|[A-Za-z0-9_-]+)=([0-9A-Fa-f]{2}(?::[0-9A-Fa-f]{2}){5})\z/i', $segment, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }
}
