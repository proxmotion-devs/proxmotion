<?php

declare(strict_types=1);

namespace App\Provisioning\Network;

use App\Domain\Infrastructure\FirewallChecker;
use App\Models\Server;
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

        if (! $firewall->enabled || ! $firewall->ebtables
            || $this->firewallChecker->problems($container, $server)['problems'] !== []) {
            throw new ProvisioningException('Check the Proxmox datacenter and LXC guest firewall before starting the container.');
        }
    }
}
