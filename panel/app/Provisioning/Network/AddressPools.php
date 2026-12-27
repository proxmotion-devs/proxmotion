<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Models\IpPool;
use App\Models\NetworkBridge;
use App\Models\Server;
use App\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Database\Eloquent\Collection;

/**
 * The IP pools of a server's location: those it can take addresses from, and
 * for the others the reason why not, so a server without an address can be
 * given one from its page (docs/adr/0097).
 */
final readonly class AddressPools
{
    public function __construct(private NetworkCards $cards) {}

    /**
     * Whether a pool still has a free address is not looked at here: the
     * allocator decides that under its lock.
     *
     * @return array{usable: list<IpPool>, refused: list<array{pool: IpPool, reason: ProvisioningException}>}
     */
    public function for(Server $server): array
    {
        $bridges = NetworkBridge::query()->where('node_id', $server->node_id)->where('is_active', true)->pluck('name')->all();
        $networks = array_map(fn (array $card) => $card['bridge'].'|'.($card['vlan_tag'] ?? ''), $this->cards->cards($server));
        $usable = [];
        $refused = [];

        /** @var Collection<int, IpPool> $pools */
        $pools = $server->location->ipPools()->orderBy('version')->orderBy('id')->get();

        foreach ($pools as $pool) {
            $reason = $this->refusal($server, $pool, $bridges, $networks);

            if ($reason === null) {
                $usable[] = $pool;
            } else {
                $refused[] = ['pool' => $pool, 'reason' => $reason];
            }
        }

        return ['usable' => $usable, 'refused' => $refused];
    }

    /**
     * The usable pools of one IP version, for "any pool".
     *
     * @return list<IpPool>
     */
    public function usable(Server $server, IpVersion $version): array
    {
        return array_values(array_filter($this->for($server)['usable'], fn (IpPool $pool) => $pool->version === $version));
    }

    /**
     * @param  array<int, mixed>  $bridges
     * @param  array<int, string>  $networks
     */
    private function refusal(Server $server, IpPool $pool, array $bridges, array $networks): ?ProvisioningException
    {
        return match (true) {
            ! $pool->is_active => new ProvisioningException('The pool is not active.'),
            $pool->network_model !== $server->network_model => new ProvisioningException('The pool is for another network model than the server’s.'),
            $pool->network_model === NetworkModel::Nat => new ProvisioningException('NAT pools have no addresses for servers.'),
            ! in_array($pool->bridge, $bridges, true) => new ProvisioningException('The server node has no bridge :bridge.', ['bridge' => $pool->bridge]),
            count($networks) >= NetworkCards::MAX_CARDS && ! in_array(NetworkCards::key($pool), $networks, true) => new ProvisioningException('A server can have at most :count network cards.', ['count' => (string) NetworkCards::MAX_CARDS]),
            default => null,
        };
    }
}
