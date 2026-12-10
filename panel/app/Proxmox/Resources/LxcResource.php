<?php

declare(strict_types=1);

namespace App\Proxmox\Resources;

use App\Proxmox\Data\TerminalProxyTicket;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxRequestFailed;
use App\Proxmox\ProxmoxClient;
use InvalidArgumentException;
use SensitiveParameter;

final class LxcResource
{
    use GuestFirewall;

    private readonly string $base;

    public function __construct(private readonly ProxmoxClient $client, string $node)
    {
        $this->base = '/nodes/'.rawurlencode($node).'/lxc';
    }

    /**
     * Create a stopped, unprivileged container so the caller can install its
     * firewall before the first boot. Nesting is on, as Proxmox sets it for new
     * unprivileged containers: without it systemd 257 and newer (Debian 13)
     * fail to mount /tmp, /run/lock and /dev/mqueue and the system boots
     * degraded (verified 2026-12-09, PVE 9.3.1). Tokens of other users than
     * root@pam may set it; other feature flags they may not.
     *
     * @param  array{vmid: int, ostemplate: string, rootfs: string, hostname: string, cores: int, memory: int, net0: string, pool?: string, description?: string, nameserver?: string, password?: string, 'ssh-public-keys'?: string}  $config
     */
    public function create(#[SensitiveParameter] array $config): Upid
    {
        $result = $this->client->post($this->base, [
            ...$config,
            'unprivileged' => 1,
            'features' => 'nesting=1',
            'start' => 0,
            'onboot' => 0,
        ]);

        return $this->upid($result);
    }

    /** @return array<string, mixed>|null */
    public function config(int $vmid, bool $current = false): ?array
    {
        try {
            return $this->read($vmid, 'config', $current ? ['current' => 1] : []);
        } catch (ProxmoxRequestFailed $e) {
            if ($e->status === 500 && str_contains($e->getMessage(), 'does not exist')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @phpstan-impure
     */
    public function status(int $vmid): array
    {
        return $this->read($vmid, 'status/current');
    }

    public function terminalProxy(int $vmid): TerminalProxyTicket
    {
        $result = $this->client->post($this->path($vmid, 'termproxy'));

        return TerminalProxyTicket::fromApi(is_array($result) ? $result : []);
    }

    /**
     * With $forceTimeout, a shutdown stops the container once that many seconds have passed (docs/adr/0058).
     */
    public function power(int $vmid, string $action, ?int $forceTimeout = null): Upid
    {
        if (! in_array($action, ['start', 'shutdown', 'stop', 'reboot'], true)) {
            throw new InvalidArgumentException('Unsupported LXC power action.');
        }

        $params = $action === 'shutdown' && $forceTimeout !== null ? ['forceStop' => 1, 'timeout' => $forceTimeout] : [];

        return $this->upid($this->client->post($this->path($vmid, "status/{$action}"), $params));
    }

    public function destroy(int $vmid): Upid
    {
        return $this->upid($this->client->delete($this->path($vmid), [
            'purge' => 1,
            'destroy-unreferenced-disks' => 1,
        ]));
    }

    /**
     * @param  array<string, int>  $query
     * @return array<string, mixed>
     */
    private function read(int $vmid, string $suffix, array $query = []): array
    {
        $result = $this->client->get($this->path($vmid, $suffix), $query);

        /** @var array<string, mixed> */
        return is_array($result) ? $result : [];
    }

    private function upid(mixed $result): Upid
    {
        return Upid::parse(is_string($result) ? $result : '');
    }

    private function path(int $vmid, string $suffix = ''): string
    {
        return "{$this->base}/{$vmid}".($suffix === '' ? '' : "/{$suffix}");
    }
}
