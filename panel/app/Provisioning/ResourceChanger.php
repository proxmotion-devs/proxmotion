<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Enums\IpVersion;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\Network\NetworkCards;
use App\Provisioning\Placement\NodePlacer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Changes an active server's resources (upgrade/downgrade). Like creating,
 * the new capacity and addresses are reserved under the location's lock;
 * the Proxmox work runs as a task (ChangeResourcesPipeline).
 *
 * Rules: the disk only grows (a smaller disk keeps its size), CPU and memory
 * of a running VM take effect at its next restart unless $reboot, the server
 * stays on its node (no migration), and the primary address of each IP
 * version is never released; surplus addresses are the newest ones.
 */
final readonly class ResourceChanger
{
    public function __construct(
        private NodePlacer $placer,
        private IpAllocator $ips,
        private TaskRunner $tasks,
    ) {}

    /**
     * @throws ProvisioningException when the node lacks capacity, no addresses are free or another task runs
     */
    public function request(Server $server, ResourceChange $change, User|ApiToken $actor, ?string $ipAddress): Task
    {
        if ($server->status !== ServerStatus::Active) {
            throw ProvisioningException::notWhile($server);
        }

        $before = $this->resourcesOf($server);

        $task = Cache::lock("provisioning:location:{$server->location_id}", 30)->block(15, function () use ($server, $change, $actor) {
            return DB::transaction(function () use ($server, $change, $actor) {
                $server->refresh();
                $target = $this->target($server, $change->spec);
                $before = TaskDetails::snapshot($server);

                if (! $this->placer->fitsChange($server, $target)) {
                    throw new ProvisioningException("The server's node does not have enough free capacity for these resources.");
                }

                $growsDisk = $target->diskMib > $server->disk_mib;

                // Resizing a disk with snapshots is verified only on some storage types (docs/adr/0051 §3).
                if ($growsDisk && $server->storage?->growsWithSnapshots() !== true && $server->snapshots()->exists()) {
                    throw new ProvisioningException('The disk cannot grow while the server has snapshots. Delete them first.');
                }

                $addressesBefore = $server->ipAddresses()->count();
                $release = $this->reserveAddresses($server, $target);
                // Released addresses stay assigned until the task releases them.
                $added = $server->ipAddresses()->count() > $addressesBefore;

                $server->forceFill([
                    'package_id' => $change->package?->id,
                    'cpu_cores' => $target->cpuCores,
                    'memory_mib' => $target->memoryMib,
                    'port_speed_mbps' => $target->portSpeedMbps,
                    'traffic_bytes' => $target->trafficBytes,
                    ...$target->limits->columns(),
                    ...$target->slots->columns(),
                ])->save();

                (new NetworkCards)->reserve($server, $release);

                return $this->tasks->start($server, TaskType::ChangeResources, $actor, input: [
                    'release_address_ids' => $release,
                    // A new address may be the first of its version (the primary), which
                    // GuestAddresses::additional() leaves out but the guest still needs.
                    'addresses_added' => $added,
                    'reboot' => $change->reboot,
                    'grow_disk' => $growsDisk,
                    'target_disk_mib' => $target->diskMib,
                ], allowedFrom: [ServerStatus::Active], before: $before);
            });
        });

        $after = $this->resourcesOf($server->refresh());
        // The disk grows in the task (servers.disk_mib follows then); record its target size.
        $after['disk_mib'] = max($after['disk_mib'], (int) ($task->input['target_disk_mib'] ?? 0));

        AuditLog::record('server.resources_changed', $actor, $server, [
            'hostname' => $server->hostname,
            'before' => $before,
            'after' => $after,
        ], $ipAddress);

        return $task;
    }

    /**
     * The requested resources, with the disk never smaller than now.
     */
    private function target(Server $server, ServerSpec $spec): ServerSpec
    {
        return new ServerSpec(
            cpuCores: $spec->cpuCores,
            memoryMib: $spec->memoryMib,
            diskMib: max($server->disk_mib, $spec->diskMib),
            ipv4Count: $spec->ipv4Count,
            ipv6Count: $spec->ipv6Count,
            portSpeedMbps: $spec->portSpeedMbps,
            trafficBytes: $spec->trafficBytes,
            limits: $spec->limits,
            slots: $spec->slots,
        );
    }

    /**
     * Assign additional addresses now; return the ids of surplus ones, which
     * the task releases once they are out of the VM's firewall.
     *
     * @return list<int>
     *
     * @throws ProvisioningException
     */
    private function reserveAddresses(Server $server, ServerSpec $target): array
    {
        // Addresses a failed earlier task was to release do not count; this task releases them.
        $pending = PendingReleases::of($server);
        $release = $pending;
        $existingPool = $server->ipAddresses()->with('pool')->first()?->pool;

        foreach ([IpVersion::V4->value => $target->ipv4Count, IpVersion::V6->value => $target->ipv6Count] as $number => $wanted) {
            $version = IpVersion::from($number);
            $current = $server->ipAddresses()->whereHas('pool', fn ($query) => $query->where('version', $version))->whereNotIn('id', $pending)->count();

            if ($wanted > $current) {
                $missing = $wanted - $current;
                $location = $server->location;

                if ($version === IpVersion::V4) {
                    $pool = $this->ips->sameNetworkPools($location, $server->network_model, IpVersion::V4, $existingPool)
                        ->first(fn ($candidate) => $this->ips->freeIpv4Count($candidate, $server) >= $missing)
                        ?? throw ProvisioningException::noAddresses('IPv4');
                    $this->ips->assign($server, $pool, $missing, null, 0, compatibleWith: $server);
                    $existingPool ??= $pool;
                } else {
                    $pool = $this->ips->sameNetworkPools($location, $server->network_model, IpVersion::V6, $existingPool)->first();

                    if ($pool === null && $target->ipv4Count === 0) {
                        throw ProvisioningException::noAddresses('IPv6');
                    }

                    $this->ips->assign($server, null, 0, $pool, $missing);
                    $existingPool ??= $pool;
                }
            } elseif ($wanted < $current) {
                foreach ($this->ips->surplus($server, $version, $wanted, except: $pending) as $address) {
                    $release[] = $address->id;
                }
            }
        }

        return $release;
    }

    /**
     * @return array<string, int|float|null>
     */
    private function resourcesOf(Server $server): array
    {
        return [
            'cpu_cores' => $server->cpu_cores,
            'memory_mib' => $server->memory_mib,
            'disk_mib' => $server->disk_mib,
            'ipv4_count' => $server->ipAddresses()->whereHas('pool', fn ($query) => $query->where('version', IpVersion::V4))->count(),
            'ipv6_count' => $server->ipAddresses()->whereHas('pool', fn ($query) => $query->where('version', IpVersion::V6))->count(),
            'port_speed_mbps' => $server->port_speed_mbps,
            'traffic_bytes' => $server->traffic_bytes,
            ...ResourceLimits::of($server)->columns(),
            ...BackupSlots::of($server)->columns(),
        ];
    }
}
