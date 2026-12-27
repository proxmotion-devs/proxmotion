<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Enums\GuestType;
use App\Models\IpAddress;
use App\Models\Server;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\VmOwnership;
use App\Proxmox\Data\GuestNetworkInterface;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use App\Support\Network\Cidr;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the guest agent reports from inside a running server, compared with the
 * addresses the panel assigned (docs/adr/0089). Shown only: nothing the guest
 * says is stored, assigned or acted on, as whoever controls it decides what
 * its agent answers.
 *
 * @phpstan-type Address array{address: string, state: 'managed'|'unmanaged'|'conflict'|'internal', pool: string|null, server: array{uuid: string, hostname: string}|null}
 * @phpstan-type Observation array{available: bool, observed_at: string, hostname: string|null, system: string|null, interfaces: list<array{name: string, mac: string|null, card: int|null, addresses: list<Address>}>, missing: list<string>}
 */
final class GuestObservation
{
    private const int MAX_INTERFACES = 32;

    private const int MAX_ADDRESSES = 64;

    /** Addresses every system gives itself. */
    private const array OWN_NETWORKS = ['127.0.0.0/8', '::1/128', '169.254.0.0/16', 'fe80::/10'];

    public function __construct(private readonly ProxmoxClientFactory $clients, private readonly NetworkCards $cards) {}

    /**
     * Null for containers, which have no guest agent.
     *
     * @return Observation|null
     */
    public function read(Server $server): ?array
    {
        if ($server->guest_type === GuestType::Lxc) {
            return null;
        }

        try {
            $client = $this->clients->forCluster($server->cluster()->firstOrFail());
            app(VmOwnership::class)->assertServer($client, $server);
            $agent = $client->guestAgent($server->node->name);
            $interfaces = $agent->networkInterfaces($server->vmid);
        } catch (ProxmoxException|ForeignVm) {
            return ['available' => false, 'observed_at' => now()->toIso8601String(), 'hostname' => null, 'system' => null, 'interfaces' => [], 'missing' => []];
        }

        // Older agents lack these; the addresses are worth showing without them.
        try {
            $hostname = $agent->hostName($server->vmid);
            $system = $agent->osInfo($server->vmid)->name;
        } catch (ProxmoxException) {
            $hostname ??= null;
            $system = null;
        }

        return [
            'available' => true,
            'observed_at' => now()->toIso8601String(),
            'hostname' => $hostname,
            'system' => $system,
            ...$this->compare($server, $interfaces),
        ];
    }

    /**
     * @param  list<GuestNetworkInterface>  $interfaces
     * @return array{interfaces: list<array{name: string, mac: string|null, card: int|null, addresses: list<Address>}>, missing: list<string>}
     */
    private function compare(Server $server, array $interfaces): array
    {
        // Cards follow the addresses, so a server without one is known by its stored cards.
        $cards = $server->mac_address === null ? [] : [strtolower($server->mac_address) => 0];
        foreach ($server->network_cards ?? [] as $index => $card) {
            if ($card['mac'] !== null) {
                $cards[strtolower($card['mac'])] = (int) $index;
            }
        }
        foreach ($this->cards->cards($server) as $index => $card) {
            if ($card['mac'] !== null) {
                $cards[strtolower($card['mac'])] = $index;
            }
        }

        $managed = array_values($server->ipAddresses()->pluck('address')->map(fn (string $address): string => Cidr::canonical($address))->all());
        $seen = [];
        $listed = [];

        foreach (array_slice($interfaces, 0, self::MAX_INTERFACES) as $interface) {
            $addresses = array_values(array_unique(array_map(
                Cidr::canonical(...),
                array_filter(array_slice($interface->addresses, 0, self::MAX_ADDRESSES), self::worthShowing(...)),
            )));

            if ($addresses !== []) {
                $listed[] = [$interface, $addresses];
                array_push($seen, ...$addresses);
            }
        }

        $known = $this->poolAddresses($server, array_values(array_diff($seen, $managed)));

        return [
            'interfaces' => array_map(function (array $entry) use ($cards, $managed, $known): array {
                [$interface, $addresses] = $entry;
                $card = $interface->mac === null ? null : ($cards[$interface->mac] ?? null);

                return [
                    'name' => mb_scrub(mb_substr(mb_scrub($interface->name), 0, 100)),
                    'mac' => $interface->mac !== null && preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/', $interface->mac) === 1 ? $interface->mac : null,
                    'card' => $card,
                    'addresses' => array_map(fn (string $address): array => self::classify($address, $card !== null, $managed, $known), $addresses),
                ];
            }, $listed),
            'missing' => array_values(array_diff($managed, $seen)),
        ];
    }

    /**
     * @param  list<string>  $managed
     * @param  Collection<string, IpAddress>  $known
     * @return Address
     */
    private static function classify(string $address, bool $onCard, array $managed, Collection $known): array
    {
        $record = $known->get($address);

        return [
            'address' => $address,
            'state' => match (true) {
                in_array($address, $managed, true) => 'managed',
                // Bridges, tunnels and containers inside the server have networks of their own.
                ! $onCard => 'internal',
                $record?->server_id !== null => 'conflict',
                default => 'unmanaged',
            },
            'pool' => $onCard ? $record?->pool->name : null,
            // Null when the viewer's resource scope hides the other server.
            'server' => $onCard && $record?->server !== null ? ['uuid' => $record->server->uuid, 'hostname' => $record->server->hostname] : null,
        ];
    }

    /**
     * The pool addresses of the server's location among those seen; private
     * ranges may exist again in another location.
     *
     * @param  list<string>  $addresses
     * @return Collection<string, IpAddress>
     */
    private function poolAddresses(Server $server, array $addresses): Collection
    {
        return IpAddress::query()
            ->whereIn('address', $addresses)
            ->whereHas('pool', fn ($query) => $query->where('location_id', $server->location_id))
            ->with(['pool:id,name', 'server' => fn ($query) => $query->inScope()->select(['id', 'uuid', 'hostname', 'node_id'])])
            // One assigned to a server wins when two pools hold the same address.
            ->orderBy('server_id')
            ->get()
            ->keyBy('address');
    }

    private static function worthShowing(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach (self::OWN_NETWORKS as $network) {
            if (Cidr::parse($network)->contains($address)) {
                return false;
            }
        }

        return true;
    }
}
