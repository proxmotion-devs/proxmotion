<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Domain\Apps\AppInstaller;
use App\Domain\Apps\AppNotEligible;
use App\Domain\Firewall\ServerFirewalls;
use App\Domain\Infrastructure\ContainerCatalog;
use App\Domain\Networking\ReverseDns\ReverseDns;
use App\Enums\GuestType;
use App\Enums\IpVersion;
use App\Enums\NetworkModel;
use App\Enums\ServerOrigin;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\Cluster;
use App\Models\IpAddress;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\PlacementGroup;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Placement\NodePlacer;
use App\Provisioning\Placement\PlacementRules;
use App\Proxmox\Exceptions\ProxmoxException;
use App\Proxmox\ProxmoxClientFactory;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reserves everything a new server needs (node, storage, VMID, IPs) and queues
 * the Proxmox work. Reservation happens under a per-location lock inside one
 * transaction, so concurrent orders can't take the same capacity, VMID or IP.
 */
final readonly class ServerCreator
{
    public const string INACTIVE_TEMPLATE = 'An inactive OS template can only be used for a server without a billing system: it becomes a test server.';

    public function __construct(
        private NodePlacer $placer,
        private IpAllocator $ips,
        private VmidAllocator $vmids,
        private TaskRunner $tasks,
        private AppInstaller $apps,
        private HostnameGenerator $hostnames,
        private ReverseDns $reverseDns,
        private ProxmoxClientFactory $clients,
    ) {}

    /**
     * @param  (Closure(Server, Task): void)|null  $recordTask  link a caller's durable record to the reservation
     * @param  (Closure(Cluster): void)|null  $admit  check the placement inside the reservation transaction
     * @param  list<int>  $busyClusters
     *
     * @throws ProvisioningException
     * @throws AppNotEligible when the app does not fit the server
     * @throws ValidationException for invalid app inputs
     */
    public function create(NewServer $order, User|ApiToken|null $actor = null, ?Closure $recordTask = null, ?Closure $admit = null, array $busyClusters = []): Server
    {
        if ($order->networkModel === NetworkModel::Nat) {
            throw ProvisioningException::unsupportedNetworkModel();
        }

        // An inactive template is not offered to customers yet: administrators try it on a test server (docs/adr/0024 §8).
        $template = $order->osTemplate;
        if ($template === null && $order->lxcArchive === null) {
            throw ProvisioningException::noTemplate();
        }

        if ($template?->is_active === false && $order->billingSystem !== null) {
            throw new ProvisioningException(self::INACTIVE_TEMPLATE);
        }

        // A package may name the OS templates its servers use; a custom server (no package) may use any (docs/adr/0040).
        if ($order->package !== null && $template !== null && ! $order->package->allowsOsTemplate($template)) {
            throw ProvisioningException::templateNotAllowed();
        }

        if ($order->hostname === null && ($order->location->hostname_template ?? '') === '') {
            throw new ProvisioningException('Enter a hostname: the location :location has no hostname template.', ['location' => $order->location->name]);
        }

        $spec = $order->spec;

        if ($order->package?->guest_type === GuestType::Lxc) {
            throw new ProvisioningException('The LXC pilot uses custom resources.');
        }

        if ($order->lxcArchive !== null && ($order->node === null || $order->package !== null || $order->billingSystem !== null
            || $template !== null || $order->app !== null
            || $order->networkModel !== NetworkModel::Bridged || $spec->ipv4Count < 1 || $spec->ipv4Count > 4 || $spec->ipv6Count !== 0
            || $spec->trafficBytes !== null || $spec->limits != new ResourceLimits || $spec->slots != new BackupSlots
        )) {
            throw new ProvisioningException('LXC requires a chosen node, custom resources, a container archive and one bridged IPv4 address per network card.');
        }

        if ($spec->ipv4Count + $spec->ipv6Count === 0) {
            throw ProvisioningException::noAddresses('IPv4');
        }

        if (($order->primaryIpv4 !== null || $order->ipv4Pool !== null) && $spec->ipv4Count === 0) {
            throw new ProvisioningException('A primary IPv4 address needs at least one IPv4 address.');
        }

        if ($order->additionalIpv4 !== [] && $order->primaryIpv4 === null) {
            throw new ProvisioningException('Choose the primary IPv4 address before additional ones.');
        }

        if ($order->additionalIpv4 !== []) {
            $chosen = [$order->primaryIpv4, ...$order->additionalIpv4];

            if (count($chosen) > $spec->ipv4Count) {
                throw new ProvisioningException('This server gets only :count IPv4 addresses.', ['count' => (string) $spec->ipv4Count]);
            }

            if (count(array_unique($chosen)) !== count($chosen)) {
                throw new ProvisioningException('Each IPv4 address can be chosen only once.');
            }
        }

        $appInputs = $order->app === null || $template === null ? [] : $this->apps->validateOrdered($order->app, $order->appInputs, $template, $spec->cpuCores, $spec->memoryMib, $spec->diskMib, $order->networkModel);

        if ($order->lxcArchive !== null) {
            $lxcNode = $order->node ?? throw ProvisioningException::noCapacity();

            try {
                $available = $this->clients->forCluster($lxcNode->cluster)->nodes()->hasContainerArchive($lxcNode->name, $order->lxcArchive);
            } catch (ProxmoxException) {
                $available = false;
            }

            if (! $available) {
                throw ValidationException::withMessages(['lxc_template' => __(ContainerCatalog::UNAVAILABLE)]);
            }
        }

        // Matches ServerMover::LOCK_SECONDS: VmidAllocator::firstFree() may make up to 52 Proxmox calls under this lock.
        return Cache::lock("provisioning:location:{$order->location->id}", 120)->block(15, function () use ($order, $spec, $appInputs, $actor, $recordTask, $admit, $busyClusters) {
            // A chosen pool or primary decides the pool; the other IPv4 addresses come from the same one.
            $chosenPool = $order->ipv4Pool;

            if ($chosenPool !== null && ! $this->ips->usableIpv4Pool($chosenPool, $order->location, $order->networkModel)) {
                throw new ProvisioningException('The IPv4 pool :pool is not an active pool of this location for the chosen network model.', ['pool' => $chosenPool->name]);
            }

            $primary = match (true) {
                $order->primaryIpv4 === null => null,
                $chosenPool !== null => $this->ips->freeIpv4Of($chosenPool, $order->primaryIpv4),
                default => $this->ips->freeAddress($order->location, $order->networkModel, IpVersion::V4, $order->primaryIpv4),
            };
            $ipv4Pool = $primary->pool ?? $chosenPool ?? $this->ips->ipv4Pool($order->location, $order->networkModel, $spec->ipv4Count);

            if ($ipv4Pool !== null && $this->ips->freeIpv4Count($ipv4Pool) < $spec->ipv4Count - count($order->additionalIpv4)) {
                throw ProvisioningException::noAddresses('IPv4');
            }

            $additional = array_map(fn (string $address) => $this->ips->freeAddress($order->location, $order->networkModel, IpVersion::V4, $address), $order->additionalIpv4);
            if ($order->networkModel === NetworkModel::Routed && $primary !== null) {
                foreach ($additional as $address) {
                    if (NetworkCards::key($address->pool) === NetworkCards::key($primary->pool) && $address->mac_address !== null && strcasecmp($address->mac_address, (string) $primary->mac_address) !== 0) {
                        throw new ProvisioningException(':address needs its own MAC address and cannot be combined with :primary.', ['address' => $address->address, 'primary' => $primary->address]);
                    }
                }
            }
            $ipv6Pool = $spec->ipv6Count === 0
                ? null
                : $this->ips->sameNetworkPools($order->location, $order->networkModel, IpVersion::V6, $ipv4Pool)->first()
                    ?? $this->ips->ipv6Pool($order->location, $order->networkModel, $spec->ipv6Count);

            // Without an IPv6 pool in the location the server gets IPv4 only, but never no address at all.
            if ($ipv4Pool === null && $ipv6Pool === null) {
                throw ProvisioningException::noAddresses('IPv6');
            }

            $bridge = ($ipv4Pool ?? $ipv6Pool)->bridge ?? 'vmbr0';

            $rules = new PlacementRules(
                groups: $this->placementGroups($order),
                node: $order->node,
                storage: $order->storage,
                busyClusters: $busyClusters,
                bridges: array_values(array_unique([...array_map(fn (IpAddress $ip) => $ip->pool->bridge, $additional), ...($ipv6Pool === null ? [] : [$ipv6Pool->bridge])])),
            );
            $placement = $order->lxcArchive === null
                ? $this->placer->place($order->location, $spec, $order->osTemplate ?? throw ProvisioningException::noTemplate(), $bridge, $rules)
                : $this->placer->placeContainer($order->node ?? throw ProvisioningException::noCapacity(), $order->location, $spec, $bridge, $rules);
            $cluster = $placement->node->cluster;
            $vmid = $this->vmids->firstFree($cluster);

            return self::recorded(fn () => DB::transaction(function () use ($order, $spec, $placement, $cluster, $vmid, $ipv4Pool, $ipv6Pool, $primary, $additional, $appInputs, $actor, $recordTask, $admit) {
                if ($recordTask !== null) {
                    Location::query()->whereKey($order->location->id)->lockForUpdate()->firstOrFail();
                }

                if ($admit !== null) {
                    $admit($cluster);
                }

                $this->vmids->assertAvailableForReservation($cluster, $vmid);

                // Chosen before the transaction (no row lock lasts outside one): still free?
                $chosenIds = array_map(fn (IpAddress $address) => $address->id, array_filter([$primary, ...$additional]));

                if ($chosenIds !== []) {
                    $freeIds = IpAddress::query()->whereKey($chosenIds)
                        ->whereNull('server_id')->whereNull('server_move_id')->where('is_reserved', false)
                        ->lockForUpdate()->pluck('id')->all();

                    if (array_diff($chosenIds, $freeIds) !== []) {
                        throw new ProvisioningException('Some of the chosen IPv4 addresses are no longer free.');
                    }
                }

                $server = $this->insertServer($order, $placement, $cluster, $vmid);

                if ($primary !== null) {
                    $primary->forceFill(['server_id' => $server->id, 'is_primary' => true, 'assigned_at' => now()])->save();
                }

                foreach ($additional as $address) {
                    $address->forceFill(['server_id' => $server->id, 'assigned_at' => now()])->save();
                }

                $chosen = ($primary !== null ? 1 : 0) + count($additional);
                $remainingIpv4 = $spec->ipv4Count - $chosen;
                if ($order->networkModel === NetworkModel::Routed && $ipv4Pool !== null && $remainingIpv4 > 0) {
                    $compatibleMac = $primary?->mac_address;
                    if ($primary === null) {
                        $firstAssigned = $this->ips->assign($server, $ipv4Pool, 1, null, 0);
                        $compatibleMac = $firstAssigned[0]->mac_address ?? '';
                        $remainingIpv4--;
                    } else {
                        $compatibleMac ??= '';
                    }
                    $this->ips->assign($server, $ipv4Pool, $remainingIpv4, $ipv6Pool, $spec->ipv6Count, compatibleWith: $compatibleMac);
                } else {
                    $this->ips->assign($server, $ipv4Pool, $remainingIpv4, $ipv6Pool, $spec->ipv6Count);
                }

                if ($order->hostname === null) {
                    $this->nameServer($server, $order, $recordTask !== null);
                }

                if ($order->app !== null) {
                    $this->apps->queueOrdered($server, $order->app, $appInputs, $actor, null, newServer: true);
                }

                (new NetworkCards)->reserve($server);

                $task = $this->tasks->start($server, TaskType::Create, $actor);
                $recordTask?->__invoke($server, $task);

                return $server;
            }));
        });
    }

    /**
     * The placement groups the server must stay in (docs/adr/0020): the one
     * the administrator chose, else the package's groups in the location,
     * else none (null).
     *
     * @return Collection<int, PlacementGroup>|null
     *
     * @throws ProvisioningException
     */
    private function placementGroups(NewServer $order): ?Collection
    {
        $packageGroups = $order->package?->placementGroups()->with(['nodes', 'storages'])->get() ?? new Collection;
        $chosen = $order->placementGroup;

        if ($chosen !== null) {
            if ($chosen->location_id !== $order->location->id) {
                throw new ProvisioningException('The chosen placement group is not in this location.');
            }

            if ($packageGroups->isNotEmpty() && ! $packageGroups->contains('id', $chosen->id)) {
                throw new ProvisioningException('This package may not use the chosen placement group.');
            }

            return new Collection([$chosen->load(['nodes', 'storages'])]);
        }

        if ($packageGroups->isEmpty()) {
            return null;
        }

        $inLocation = $packageGroups->where('location_id', $order->location->id)->values();

        if ($inLocation->isEmpty()) {
            throw ProvisioningException::noPackageGroup();
        }

        return $inLocation;
    }

    /** @return array{ipv4Free: int, ipv4Placeable: int, ipv4Fits: int|null, ipv6Free: int|null, ipv6Fits: int|null, placementProblem: string|null} */
    public function preview(NewServer $order, int $quantity): array
    {
        $spec = $order->spec;
        $pools = $this->ips->sameNetworkPools($order->location, $order->networkModel, IpVersion::V4);
        $counts = $pools->mapWithKeys(fn (IpPool $pool) => [$pool->id => $this->ips->freeIpv4Count($pool)]);
        $ipv4Fits = $spec->ipv4Count > 0 ? 0 : null;
        $ipv4Placeable = 0;
        $ipv6Pool = $this->ips->ipv6Pool($order->location, $order->networkModel, $spec->ipv6Count);
        $ipv6Free = $ipv6Pool === null ? null : $this->ips->freeIpv6CountUpTo($ipv6Pool, $spec->ipv6Count * $quantity);
        $ipv6Fits = $ipv6Free === null ? null : intdiv($ipv6Free, $spec->ipv6Count);
        $placementProblem = null;

        try {
            $template = $order->osTemplate ?? throw ProvisioningException::noTemplate();
            $rules = new PlacementRules(groups: $this->placementGroups($order));

            if ($ipv4Fits === null) {
                if ($ipv6Pool === null) {
                    throw ProvisioningException::noAddresses('IPv6');
                }

                $this->placer->place($order->location, $spec, $template, $ipv6Pool->bridge ?? 'vmbr0', $rules);
            } else {
                $bridgeProblems = [];
                $allocationBlocked = false;

                foreach ($pools as $pool) {
                    $free = $counts->get($pool->id, 0);
                    $bridge = $pool->bridge ?? 'vmbr0';

                    if ($free < $spec->ipv4Count) {
                        continue;
                    }

                    if (! array_key_exists($bridge, $bridgeProblems)) {
                        try {
                            $this->placer->place($order->location, $spec, $template, $bridge, $rules);
                            $bridgeProblems[$bridge] = null;
                        } catch (ProvisioningException $e) {
                            $bridgeProblems[$bridge] = $e->translatedMessage();
                        }
                    }

                    if ($bridgeProblems[$bridge] !== null) {
                        $allocationBlocked = true;
                        if ($ipv4Fits < $quantity) {
                            $placementProblem ??= $bridgeProblems[$bridge];
                        }

                        continue;
                    }

                    $ipv4Placeable += $free;

                    // The allocator exhausts pools in order and stops on the first bridge that cannot place a server.
                    if (! $allocationBlocked) {
                        $ipv4Fits += intdiv($free, $spec->ipv4Count);
                    }
                }

                if ($ipv4Fits === 0 && $placementProblem === null) {
                    throw ProvisioningException::noAddresses('IPv4');
                }
            }
        } catch (ProvisioningException $e) {
            $placementProblem = $e->translatedMessage();
        }

        return ['ipv4Free' => $counts->sum(), 'ipv4Placeable' => $ipv4Placeable, 'ipv4Fits' => $ipv4Fits, 'ipv6Free' => $ipv6Free, 'ipv6Fits' => $ipv6Fits, 'placementProblem' => $placementProblem];
    }

    /**
     * The hostname from the location's template (docs/adr/0031), which also
     * becomes the PTR of the primary address of each version. The Proxmox VM
     * is named after it, so cloud-init sets it at the first boot.
     *
     * @throws ProvisioningException
     */
    private function nameServer(Server $server, NewServer $order, bool $checkCollision): void
    {
        $hostname = $this->hostnames->generate($server, $order->location);

        if ($checkCollision && Server::query()->occupying()->where('location_id', $order->location->id)
            ->whereKeyNot($server->id)
            ->where('hostname', $hostname)->exists()) {
            throw new ProvisioningException('The hostname :hostname is already in use in this location.', ['hostname' => $hostname]);
        }

        $server->forceFill(['hostname' => $hostname])->save();

        // Primary first within each version (Server::ipAddresses()).
        $byVersion = $server->ipAddresses()->with('pool')->get()->groupBy(fn (IpAddress $address) => $address->pool->version->value);

        foreach ($byVersion as $addresses) {
            $this->reverseDns->setGenerated($addresses->firstOrFail(), $hostname);
        }
    }

    private function insertServer(NewServer $order, Placement\Placement $placement, Cluster $cluster, int $vmid): Server
    {
        $server = new Server;
        $server->forceFill([
            'package_id' => $order->package?->id,
            'location_id' => $order->location->id,
            'cluster_id' => $cluster->id,
            'node_id' => $placement->node->id,
            'storage_id' => $placement->storage->id,
            'os_template_id' => $order->osTemplate?->id,
            'vmid' => $vmid,
            'guest_type' => $order->lxcArchive === null ? GuestType::Qemu : GuestType::Lxc,
            'lxc_archive' => $order->lxcArchive,
            // Without one, named from its addresses once they are assigned (nameServer()).
            'hostname' => strtolower($order->hostname ?? ''),
            'status' => ServerStatus::Pending,
            'origin' => ServerOrigin::Provisioned,
            'network_model' => $order->networkModel,
            'cpu_cores' => $order->spec->cpuCores,
            'memory_mib' => $order->spec->memoryMib,
            'disk_mib' => $order->spec->diskMib,
            'port_speed_mbps' => $order->spec->portSpeedMbps,
            'traffic_bytes' => $order->spec->trafficBytes,
            ...$order->spec->limits->columns(),
            ...$order->spec->slots->columns(),
            'root_password' => $order->rootPassword,
            // The billing system may fetch the initial password once (docs/adr/0007).
            'root_password_unrevealed' => true,
            'ssh_keys' => $order->sshKeys,
            'billing_system_id' => $order->billingSystem?->id,
            'external_id' => $order->externalId,
            'external_client_id' => $order->externalClientId,
            // A server of an inactive template is a test server (docs/adr/0024 §8).
            'is_test' => $order->osTemplate?->is_active === false,
        ])->save();

        // The package's firewall rule set (docs/adr/0035 §3).
        $ruleset = $order->package?->firewallRuleset;

        if ($ruleset !== null && $ruleset->is_active) {
            ServerFirewalls::startWith($server, $ruleset);
        }

        return $server;
    }

    /**
     * Records the server. Two orders at once can still meet in the database
     * (the same service id, or a VMID Proxmox handed out twice while the
     * location's lock had expired); the unique indexes refuse the second.
     *
     * @param  Closure(): Server  $record
     */
    private static function recorded(Closure $record): Server
    {
        try {
            return $record();
        } catch (UniqueConstraintViolationException) {
            throw new ProvisioningException('Another order took the same service id or VMID at the same time. Try again.');
        }
    }
}
