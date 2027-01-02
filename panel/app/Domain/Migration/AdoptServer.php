<?php

declare(strict_types=1);

namespace App\Domain\Migration;

use App\Domain\Access\AccessScope;
use App\Domain\Networking\ProtectedAddresses;
use App\Enums\NetworkModel;
use App\Enums\OsPlatform;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Models\BillingSystem;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\Node;
use App\Models\OsTemplate;
use App\Models\Package;
use App\Models\Server;
use App\Models\ServerMove;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Models\User;
use App\Provisioning\BackupSlots;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Network\NetworkConfig;
use App\Provisioning\ResourceLimits;
use App\Provisioning\TaskDetails;
use App\Proxmox\Data\BootDisk;
use App\Proxmox\Data\VmResource;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Takes over an existing Proxmox VM: records it as a server managed by the panel.
 * Nothing is changed on Proxmox — the VM is not restarted or reconfigured.
 */
final readonly class AdoptServer
{
    public function __construct(
        private ProxmoxClientFactory $clients,
        private NetworkConfig $network,
        private ProtectedAddresses $protected,
    ) {}

    /**
     * The QEMU VMs of the cluster's resource pool (of the whole cluster without
     * one) that the panel doesn't manage yet. Guests outside the pool are never
     * listed (docs/adr/0071): moved into the pool on Proxmox, a VM becomes a
     * candidate at the next look.
     *
     * @return list<VmResource>
     */
    public function candidates(Cluster $cluster): array
    {
        // Servers moving into the cluster hold their VMID (docs/adr/0037 §6).
        $managed = [...Server::query()->occupying()->where('cluster_id', $cluster->id)->pluck('vmid')->all(), ...ServerMove::heldVmids($cluster), ...TemplateCopy::heldVmids($cluster)];
        $scope = AccessScope::current();
        $allowedNodes = $scope->unrestricted
            ? null
            : Node::query()->inScope($scope)->where('cluster_id', $cluster->id)->pluck('name')->all();

        return array_values(array_filter(
            $this->clients->forCluster($cluster)->cluster()->guests(),
            fn (VmResource $vm) => ! $vm->template && $vm->type === 'qemu' && ! in_array($vm->vmid, $managed, true)
                // guests() filters by the pool already; kept for clients built without it.
                && ($cluster->resource_pool === null || $vm->pool === $cluster->resource_pool)
                && ($allowedNodes === null || in_array($vm->node, $allowedNodes, true)),
        ));
    }

    /**
     * @param  list<int>  $ipAddressIds  free addresses of the cluster's location the VM already uses; the first of each version is the primary one
     * @param  string|null  $rootPassword  its password today as the administrator knows it: stored, never tried or set
     *
     * @throws ProvisioningException
     */
    public function adopt(Cluster $cluster, int $vmid, ?Package $package, NetworkModel $networkModel, array $ipAddressIds, ?User $actor = null, ?string $externalId = null, ?string $externalClientId = null, ?BillingSystem $billingSystem = null, ?OsTemplate $osTemplate = null, #[SensitiveParameter] ?string $rootPassword = null): Server
    {
        // NAT servers need the panel's NAT gateway, which does not exist yet.
        if ($networkModel === NetworkModel::Nat) {
            throw ProvisioningException::unsupportedNetworkModel();
        }

        $vm = collect($this->candidates($cluster))->firstWhere('vmid', $vmid)
            ?? throw new ProvisioningException('VM :vmid was not found, is already managed, or is not in the resource pool.', ['vmid' => (string) $vmid]);

        $node = Node::query()->inScope()->where('cluster_id', $cluster->id)->where('name', $vm->node)->first()
            ?? throw new ProvisioningException('The node of this VM has not been synced yet. Sync the cluster first.');

        // /cluster/resources does not always know the disk size; the config does (read only).
        $config = $this->clients->forCluster($cluster)->qemu($vm->node)->config($vm->vmid) ?? [];
        $bootDisk = BootDisk::fromConfig($config);
        $platform = self::platform($config);

        // Its scripts, apps and administrator account follow the template: never the other platform's.
        if ($osTemplate !== null && $platform !== null && $osTemplate->platform !== $platform) {
            throw new ProvisioningException('The OS template :template does not fit VM :vmid: its OS type on Proxmox is of another platform.', ['template' => $osTemplate->name, 'vmid' => (string) $vm->vmid]);
        }

        // A locked VM is busy or half-made: an unfinished clone has no disk yet,
        // and only root may remove the lock (`qm unlock`).
        $lock = $vm->lock ?? (is_string($config['lock'] ?? null) ? $config['lock'] : null);

        if ($lock !== null) {
            throw new ProvisioningException('VM :vmid is locked (:lock) on Proxmox, e.g. by an unfinished clone, migration or backup. Wait for it, or unlock it on the node (qm unlock :vmid) if nothing is running, then adopt it.', ['vmid' => (string) $vm->vmid, 'lock' => $lock]);
        }

        if ($bootDisk === null) {
            throw new ProvisioningException('VM :vmid has no disk to boot from, so it cannot be adopted.', ['vmid' => (string) $vm->vmid]);
        }

        // A VM the panel made for one of its servers (its notes say which) is that server's
        // while the server exists; one of a server the panel no longer knows (e.g. a
        // database restored from before it) may be adopted again.
        $named = preg_match_all('/(?:Managed by Proxmotion\. Server|Proxmotion server) ([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', is_string($config['description'] ?? null) ? $config['description'] : '', $uuids) > 0
            ? array_map(strtolower(...), $uuids[1])
            : [];

        if ($named !== [] && Server::query()->whereIn('uuid', $named)->where('status', '!=', ServerStatus::Terminated)->exists()) {
            throw new ProvisioningException('VM :vmid was made by Proxmotion for another server (see its notes), so it cannot be adopted.', ['vmid' => (string) $vm->vmid]);
        }

        $diskMib = $vm->diskBytes !== null ? intdiv($vm->diskBytes, 1024 ** 2) : $bootDisk->sizeMib;
        // /cluster/resources may not know the memory yet (maxmem 0 right after a VM was created): the config does.
        $memoryMib = $vm->memoryBytes !== null ? intdiv($vm->memoryBytes, 1024 ** 2) : self::configMemoryMib($config);
        $storageId = $bootDisk->storage !== null
            ? $node->storages()->where('name', $bootDisk->storage)->value('id')
            : null;
        $macAddress = $this->network->macAddress($config);

        // The MAC is what later tells the panel the VM under this VMID is still this one
        // (VmOwnership): without a network interface it could not tell.
        if ($macAddress === null) {
            throw new ProvisioningException('VM :vmid has no network interface (net0) with a MAC address, so it cannot be adopted.', ['vmid' => (string) $vm->vmid]);
        }

        return Cache::lock("provisioning:location:{$cluster->location_id}", 30)->block(15, function () use ($cluster, $vm, $node, $storageId, $package, $networkModel, $ipAddressIds, $actor, $externalId, $externalClientId, $diskMib, $memoryMib, $macAddress, $billingSystem, $config, $osTemplate, $platform, $rootPassword) {
            return DB::transaction(function () use ($cluster, $vm, $node, $storageId, $package, $networkModel, $ipAddressIds, $actor, $externalId, $externalClientId, $diskMib, $memoryMib, $macAddress, $billingSystem, $config, $osTemplate, $platform, $rootPassword) {
                Cluster::query()->whereKey($cluster->id)->lockForUpdate()->firstOrFail();

                $taken = Server::query()->occupying()->where('cluster_id', $cluster->id)->where('vmid', $vm->vmid)->exists()
                    || in_array($vm->vmid, [...ServerMove::heldVmids($cluster), ...TemplateCopy::heldVmids($cluster)], true);

                if ($taken) {
                    throw new ProvisioningException('VM :vmid was not found, is already managed, or is not in the resource pool.', ['vmid' => (string) $vm->vmid]);
                }

                $addresses = IpAddress::query()
                    ->with('pool')
                    ->whereIn('id', $ipAddressIds)
                    ->whereNull('server_id')
                    ->whereNull('server_move_id')
                    ->where('is_reserved', false)
                    ->whereHas('pool', fn ($query) => $query->where('location_id', $cluster->location_id))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($addresses->count() !== count(array_unique($ipAddressIds))) {
                    throw new ProvisioningException('Some of the selected IP addresses are not free or belong to another location.');
                }

                $this->checkAddresses($addresses, $networkModel);

                // In the order they were given: the first of each version is the primary one.
                $order = array_flip(array_values(array_unique($ipAddressIds)));
                $addresses = $addresses->sortBy(fn (IpAddress $address) => $order[$address->id])->values();

                $server = new Server;
                $server->forceFill([
                    'billing_system_id' => $billingSystem?->id,
                    'external_id' => $externalId,
                    'external_client_id' => $externalClientId,
                    'package_id' => $package?->id,
                    'os_template_id' => $osTemplate?->id,
                    'adopted_platform' => $osTemplate === null ? $platform : null,
                    'root_password' => $rootPassword,
                    'root_password_unrevealed' => false,
                    'root_password_unverified' => $rootPassword !== null,
                    'location_id' => $cluster->location_id,
                    'cluster_id' => $cluster->id,
                    'node_id' => $node->id,
                    'storage_id' => $storageId,
                    'vmid' => $vm->vmid,
                    'mac_address' => $macAddress,
                    'hostname' => $vm->name ?? "vm-{$vm->vmid}",
                    'status' => ServerStatus::Active,
                    'origin' => ServerOrigin::Adopted,
                    'network_model' => $networkModel,
                    // Record what the VM really has; the package is what the customer pays for.
                    'cpu_cores' => $vm->cpus ?? $package->cpu_cores ?? 1,
                    'memory_mib' => $memoryMib ?? $package->memory_mib ?? 0,
                    'disk_mib' => $diskMib,
                    'port_speed_mbps' => $package?->port_speed_mbps,
                    'traffic_bytes' => $package?->traffic_bytes,
                    ...($package !== null ? ResourceLimits::of($package)->columns() : []),
                    ...($package !== null ? BackupSlots::of($package)->columns() : []),
                    'provisioned_at' => now(),
                ])->save();

                $primarySet = [];

                foreach ($addresses as $address) {
                    $version = $address->pool->version->value;
                    $isPrimary = ! isset($primarySet[$version]);
                    $primarySet[$version] = true;

                    $address->forceFill(['server_id' => $server->id, 'is_primary' => $isPrimary, 'assigned_at' => now()])->save();
                }

                $map = [];
                foreach ($config as $name => $value) {
                    if (preg_match('/^net([0-9]+)$/', $name, $match) === 1 && (int) $match[1] >= NetworkCards::MAX_CARDS) {
                        throw new ProvisioningException('A server can have at most :count network cards.', ['count' => (string) NetworkCards::MAX_CARDS]);
                    }
                    if (preg_match('/^net([0-3])$/', $name, $match) !== 1 || ! is_string($value)) {
                        continue;
                    }
                    $parts = [];
                    foreach (explode(',', $value) as $part) {
                        [$key, $text] = array_pad(explode('=', $part, 2), 2, '');
                        $parts[$key] = $text;
                    }
                    $map[(int) $match[1]] = ['bridge' => $parts['bridge'] ?? '', 'vlan_tag' => isset($parts['tag']) ? (int) $parts['tag'] : null, 'mac' => $this->network->macAddress(['net0' => $value])];
                }
                if (count(array_unique(array_map(fn (array $card) => $card['bridge'].'|'.($card['vlan_tag'] ?? ''), $map))) !== count($map)) {
                    throw new ProvisioningException('The selected address networks must match the existing network cards, with the primary on net0.');
                }
                $server->forceFill(['network_cards' => $map])->save();
                $cards = (new NetworkCards)->cards($server);
                if (count($map) > 1 && count($cards) !== count($map)) {
                    throw new ProvisioningException('The selected address networks must match the existing network cards, with the primary on net0.');
                }
                foreach ($cards as $index => $card) {
                    if (! isset($map[$index]) || $card['bridge'] !== $map[$index]['bridge'] || $card['vlan_tag'] !== $map[$index]['vlan_tag'] || $map[$index]['mac'] === null) {
                        throw new ProvisioningException('The selected address networks must match the existing network cards, with the primary on net0.');
                    }
                }
                (new NetworkCards)->reserve($server);

                $task = new Task;
                $task->forceFill([
                    'server_id' => $server->id,
                    'node_id' => $server->node_id,
                    'user_id' => $actor?->id,
                    'type' => TaskType::Adopt,
                    'details' => array_diff_key(TaskDetails::begin($server, TaskType::Adopt, $actor, TaskDetails::snapshot($server), null), ['before' => true]),
                    'status' => TaskStatus::Succeeded,
                    'steps' => [['key' => 'adopt', 'status' => 'done', 'message' => null, 'finished_at' => now()->toIso8601String()]],
                    'started_at' => now(),
                    'finished_at' => now(),
                ])->save();

                return $server;
            });
        });
    }

    /**
     * The addresses become the server's anti-spoofing IP set once its firewall is applied:
     * never a gateway, network, broadcast or Proxmox node address, and only addresses of
     * pools of the server's network model on one bridge and VLAN, as a new server gets.
     *
     * @param  Collection<int, IpAddress>  $addresses
     *
     * @throws ProvisioningException
     */
    private function checkAddresses(Collection $addresses, NetworkModel $networkModel): void
    {
        $protected = [];

        foreach ($addresses as $address) {
            $pool = $address->pool;
            $protected[$pool->id] ??= $this->protected->for($pool);

            if (isset($protected[$pool->id][$address->address])) {
                throw new ProvisioningException(':address cannot be given to a server (:reason).', ['address' => $address->address, 'reason' => __($protected[$pool->id][$address->address])]);
            }

            if ($pool->network_model !== $networkModel) {
                throw new ProvisioningException(':address is not an address of a pool of the chosen network model.', ['address' => $address->address]);
            }

        }
    }

    /**
     * Windows or not, from the VM's OS type on Proxmox; null when that says nothing.
     *
     * @param  array<string, mixed>  $config
     */
    private static function platform(array $config): ?OsPlatform
    {
        $type = is_string($config['ostype'] ?? null) ? $config['ostype'] : '';

        return match (true) {
            preg_match('/^(win\d+|w2k\d*|wxp|wvista)$/', $type) === 1 => OsPlatform::Windows,
            preg_match('/^l\d+$/', $type) === 1 => OsPlatform::Linux,
            default => null,
        };
    }

    /**
     * The memory a VM's config gives it, in MiB: `memory` is a number or a property string
     * (`current=2048`, PVE 8+); Proxmox's default is 512 when it is not set.
     *
     * @param  array<string, mixed>  $config
     */
    private static function configMemoryMib(array $config): ?int
    {
        $memory = $config['memory'] ?? null;

        if ($memory === null) {
            return 512;
        }

        return preg_match('/^(?:current=)?(\d+)/', (string) (is_scalar($memory) ? $memory : ''), $match) === 1 && (int) $match[1] > 0
            ? (int) $match[1]
            : null;
    }
}
