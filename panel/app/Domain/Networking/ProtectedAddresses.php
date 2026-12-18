<?php

declare(strict_types=1);

namespace App\Domain\Networking;

use App\Models\IpPool;
use App\Models\NetworkBridge;
use App\Models\Node;
use App\Support\Network\Cidr;

/**
 * Addresses that must never be handed to a server: the pool's gateway, the
 * network and broadcast address, and the IPs of Proxmox nodes in the same
 * location (learned from the bridges during sync).
 */
final class ProtectedAddresses
{
    /**
     * @return array<string, string> address => reason (English translation key)
     */
    public function for(IpPool $pool): array
    {
        $protected = [];

        if ($pool->gateway !== null) {
            // Pools saved before gateways were canonicalized may spell an IPv6 gateway differently.
            $protected[Cidr::canonical($pool->gateway)] = 'Gateway';
        }

        $network = Cidr::parse($pool->network);

        if ($network->version === 4 && $network->prefix < 31) {
            $first = (int) ip2long($network->address);
            $protected[$network->address] = 'Network address';
            $protected[(string) long2ip($first + 2 ** (32 - $network->prefix) - 1)] = 'Broadcast address';
        }

        foreach ($this->nodeAddresses($pool->location_id) as $address) {
            $protected[$address] = 'Proxmox node';
        }

        return $protected;
    }

    /**
     * IPs configured on node bridges in a location, e.g. "203.0.113.11/24" → "203.0.113.11".
     *
     * @return list<string>
     */
    public function nodeAddresses(int $locationId): array
    {
        return $this->nodeAddressesByLocation([$locationId])[$locationId] ?? [];
    }

    /**
     * @param  list<int>  $locationIds
     * @return array<int, list<string>>
     */
    public function nodeAddressesByLocation(array $locationIds): array
    {
        $locationIds = array_values(array_unique(array_map('intval', $locationIds)));

        if ($locationIds === []) {
            return [];
        }

        /** @var array<int, list<string>> $byLocation */
        $byLocation = array_fill_keys($locationIds, []);

        $bridges = NetworkBridge::query()
            ->join('nodes', 'nodes.id', '=', 'network_bridges.node_id')
            ->join('clusters', 'clusters.id', '=', 'nodes.cluster_id')
            ->whereNull('nodes.deleted_at')
            ->whereIn('clusters.location_id', $locationIds)
            ->whereNotNull('network_bridges.cidr')
            ->toBase()
            ->get(['network_bridges.cidr', 'clusters.location_id']);

        foreach ($bridges as $row) {
            $ip = explode('/', (string) $row->cidr)[0];

            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $byLocation[(int) $row->location_id][] = (string) inet_ntop((string) inet_pton($ip));
            }
        }

        $nodes = Node::query()
            ->join('clusters', 'clusters.id', '=', 'nodes.cluster_id')
            ->whereNull('nodes.deleted_at')
            ->whereIn('clusters.location_id', $locationIds)
            ->toBase()
            ->get(['nodes.address', 'nodes.api_host', 'clusters.location_id']);

        foreach ($nodes as $node) {
            $locationId = (int) $node->location_id;

            foreach ([$node->address, $node->api_host] as $candidate) {
                if (is_string($candidate)) {
                    $ip = trim($candidate, '[]');

                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $byLocation[$locationId][] = (string) inet_ntop((string) inet_pton($ip));
                    }
                }
            }
        }

        return array_map(fn (array $addresses) => array_values(array_unique($addresses)), $byLocation);
    }
}
