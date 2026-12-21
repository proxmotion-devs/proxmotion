<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Enums\GuestType;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Provisioning\Exceptions\ForeignVm;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\Pipelines\CreateServerPipeline;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\Resources\QemuResource;

/**
 * Whether the VM Proxmox has under a server's VMID is really that server's,
 * before the panel changes it, runs anything inside it or shows it. A VMID
 * can be taken again on Proxmox (a VM deleted there by hand, a restore, a
 * move between clusters), and the panel must never power, configure,
 * restore over, delete or open the console of another customer's VM.
 *
 * A VM is refused when
 *  - its notes name another server of the panel (`Server <uuid>`, also the
 *    `Proxmotion server <uuid>` marker of containers);
 *  - it is not this server's while the server was never provisioned (its
 *    notes and name are not the ones the panel gave the clone);
 *  - with $strict, its notes do not name this server and its net0 MAC
 *    address differs from the server's (a VM the panel never made). The MAC
 *    check is left out where an operation of the server itself may just have
 *    changed the MAC (the later runs of a staged task).
 *
 * assertServer() also refuses a VM that is not a member of the cluster's
 * resource pool (docs/adr/0071 §2): outside it the panel acts on nothing.
 *
 * A VMID Proxmox has no VM under passes: there is nothing to protect.
 */
final readonly class VmOwnership
{
    public function __construct(private NetworkConfig $network) {}

    /**
     * Read the QEMU config of the server's VM and refuse a foreign one.
     *
     * @param  array<string, mixed>|null  $config  the config, when the caller already read it
     * @return array<string, mixed>|null the config (null when there is no VM)
     *
     * @throws ForeignVm
     */
    public function assertQemu(QemuResource $qemu, Server $server, ?array $config = null, bool $strict = true): ?array
    {
        $config ??= $qemu->config($server->vmid);
        $this->assertConfig($config, $server, $strict);

        return $config;
    }

    /**
     * Refuse a foreign VM or container under the server's VMID on its node,
     * and one outside the cluster's resource pool.
     *
     * @throws ForeignVm
     */
    public function assertServer(ProxmoxClient $client, Server $server, bool $strict = true): void
    {
        $config = $server->guest_type === GuestType::Lxc
            ? $client->lxc($server->node->name)->config($server->vmid)
            : $client->qemu($server->node->name)->config($server->vmid);

        $pool = $server->cluster->resource_pool;

        if ($config !== null && $pool !== null && ! in_array($server->vmid, $client->pools()->members($pool), true)) {
            throw ForeignVm::outsidePool($server->vmid, $pool);
        }

        if ($server->guest_type === GuestType::Lxc) {
            if ($config !== null && ! $server->matchesLxcDescription(trim(is_string($config['description'] ?? null) ? $config['description'] : ''))) {
                throw ForeignVm::refused($server->vmid);
            }

            return;
        }

        $this->assertConfig($config, $server, $strict);
    }

    /**
     * @param  array<string, mixed>|null  $config
     *
     * @throws ForeignVm
     */
    public function assertConfig(?array $config, Server $server, bool $strict = true): void
    {
        if ($config === null) {
            return;
        }

        if (self::isTemplate($config) || self::namesAnotherServer($config, $server)) {
            throw ForeignVm::refused($server->vmid);
        }

        // Never provisioned (a create that has not finished): only its own clone is its VM.
        $unprovisioned = $server->origin === ServerOrigin::Provisioned && $server->provisioned_at === null
            && ! in_array($server->status, [ServerStatus::Active, ServerStatus::Suspended], true);

        if ($unprovisioned && ! CreateServerPipeline::isOwnedConfig($config, $server)) {
            throw ForeignVm::refused($server->vmid);
        }

        // A clone a reinstall made and has not configured yet keeps the template's MAC, but its
        // notes name the server from the clone on (CreateServerPipeline::startClone()). A VM
        // with the server's name alone is not its: another VM may carry the same hostname.
        // An adopted server without notes naming it and without a recorded MAC has nothing
        // tying the VM to it: another VM may have taken the VMID since, so it is refused.
        // (Servers the panel created before it recorded MACs are still told by their clone's
        // notes, which name them.)
        if ($strict && ! $unprovisioned && ! self::namesServer($config, $server)
            && ($server->mac_address !== null || $server->origin === ServerOrigin::Adopted)) {
            $mac = $this->network->macAddress($config);

            if ($mac === null || $server->mac_address === null || strcasecmp($mac, $server->mac_address) !== 0) {
                throw ForeignVm::refused($server->vmid);
            }
        }
    }

    /**
     * Whether the VM's notes say it was made for another server. An adopted
     * server may have been adopted with notes of a server that was terminated
     * or that the panel no longer knows (AdoptServer allows that): for it only
     * a server that still lives counts, as for adoption itself, and its MAC
     * address still has to be the one recorded when it was adopted.
     *
     * @param  array<string, mixed>  $config
     */
    private static function namesAnotherServer(array $config, Server $server): bool
    {
        if (! CreateServerPipeline::belongsToAnotherServer($config, $server)) {
            return false;
        }

        if ($server->origin !== ServerOrigin::Adopted) {
            return true;
        }

        return Server::query()
            ->whereIn('uuid', CreateServerPipeline::namedServers($config))
            ->where('status', '!=', ServerStatus::Terminated)
            ->exists();
    }

    /**
     * Whether the config is a template's (templates are never a server).
     *
     * @param  array<string, mixed>  $config
     */
    public static function isTemplate(array $config): bool
    {
        return (string) ($config['template'] ?? '0') === '1';
    }

    /**
     * Whether the VM's notes name this server.
     *
     * @param  array<string, mixed>  $config
     */
    public static function namesServer(array $config, Server $server): bool
    {
        $notes = is_string($config['description'] ?? null) ? $config['description'] : '';

        return stripos($notes, "Server {$server->uuid}") !== false;
    }
}
