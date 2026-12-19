<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Models\IpAddress;
use App\Models\Server;
use App\Support\Network\Cidr;

/**
 * Builds the Proxmox network and cloud-init settings of a server from its
 * assigned addresses.
 *
 * Limitation: Proxmox's built-in cloud-init configures one IPv4 and one IPv6
 * address per interface. Additional addresses are assigned and allowed by the
 * anti-spoofing filter, but must be configured inside the OS for now.
 */
final class NetworkConfig
{
    /**
     * @param  string|null  $currentNet0  the VM's current net0, to keep its MAC address
     * @return array<string, string>
     */
    public function proxmoxParams(Server $server, ?string $currentNet0 = null): array
    {
        $addresses = $server->ipAddresses()->with('pool')->orderBy('id')->get();
        $ipv4 = $addresses->first(fn (IpAddress $address) => $address->pool->version === IpVersion::V4);
        $ipv6 = $addresses->first(fn (IpAddress $address) => $address->pool->version === IpVersion::V6);
        $primary = $ipv4 ?? $ipv6;

        $params = [];

        if ($primary !== null) {
            $params['net0'] = $this->net0($server, $primary, $currentNet0);
        }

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

    private function net0(Server $server, IpAddress $primary, ?string $currentNet0): string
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
        $mac = $primary->mac_address ?? $currentMac ?? $this->macOf($currentNet0);
        $parts = [$mac !== null ? "{$model}={$mac}" : $model, "bridge={$primary->pool->bridge}", 'firewall=1'];

        if ($primary->pool->vlan_tag !== null) {
            $parts[] = "tag={$primary->pool->vlan_tag}";
        }

        $speed = $server->port_speed_mbps;

        if ($speed !== null) {
            // Proxmox limits bandwidth in MB/s.
            $parts[] = 'rate='.rtrim(rtrim(number_format($speed / 8, 3, '.', ''), '0'), '.');
        }

        return implode(',', [...$parts, ...$preserved]);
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
