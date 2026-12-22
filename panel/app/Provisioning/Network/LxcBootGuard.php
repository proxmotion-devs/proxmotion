<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Domain\Infrastructure\FirewallChecker;
use App\Models\Server;
use App\Models\ServerDrift;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\Resources\LxcResource;
use App\Proxmox\Resources\QemuResource;

final readonly class LxcBootGuard
{
    public function __construct(private FirewallChecker $firewallChecker) {}

    /** @param array<string, mixed> $config */
    public function check(ProxmoxClient $client, LxcResource $container, Server $server, array $config): void
    {
        $interfaces = array_filter(array_keys($config), fn (string $key): bool => preg_match('/^net[0-9]+$/D', $key) === 1);

        $expected = array_map(fn (int $index) => 'net'.$index, array_keys((new NetworkCards)->cards($server)));
        $filtered = array_filter($interfaces, fn (string $key) => QemuResource::interfaceFirewalled((string) $config[$key]));

        if (! $server->node->lxc_provisioning_enabled
            || (int) ($config['unprivileged'] ?? 0) !== 1
            || array_diff($interfaces, $expected) !== [] || array_diff($expected, $interfaces) !== [] || count($filtered) !== count($expected)
            || ! QemuResource::interfaceFirewalled((string) ($config['net0'] ?? ''))) {
            throw new ProvisioningException('The LXC container is outside the unprivileged, filtered pilot network configuration.');
        }

        $firewall = $client->cluster()->firewall();

        $found = $this->firewallChecker->problems($container, $server);

        if (! $firewall->enabled || ! $firewall->ebtables
            || array_filter($found['problems'], fn (string $problem) => ! ServerDrift::isCardProblem($problem)) !== []) {
            throw new ProvisioningException('Check the Proxmox datacenter and LXC guest firewall before starting the container.');
        }

        // Containers made before trunks were closed keep starting; the drift report names them.
        $difference = array_values(array_filter($found['differences'], fn (array $difference) => $difference['problem'] !== 'network_card_trunk_open'))[0] ?? null;

        if ($difference !== null) {
            throw new ProvisioningException(':card of the container differs from the panel: it has :actual instead of :expected. Correct the card in Proxmox, then start the container again.', [
                'card' => $difference['card'],
                'actual' => self::describe($difference['problem'], $difference['actual']),
                'expected' => self::describe($difference['problem'], $difference['expected']),
            ]);
        }
    }

    /** The value as Proxmox writes it: bridge=vmbr0, tag=429, hwaddr=02:00:00:00:00:01. */
    private static function describe(string $problem, ?string $value): string
    {
        $option = match ($problem) {
            'network_card_bridge_mismatch' => 'bridge',
            'network_card_vlan_mismatch' => 'tag',
            default => 'hwaddr',
        };

        return $option.'='.($value ?? '-');
    }
}
