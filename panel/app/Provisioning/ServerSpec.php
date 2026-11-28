<?php

declare(strict_types=1);

namespace App\Provisioning;

use App\Models\Package;

/**
 * The resources of a new server: taken from a package, or entered by an admin
 * ("custom"). Units: memory and disk in MiB, traffic in bytes, port speed in Mbps.
 */
final readonly class ServerSpec
{
    public function __construct(
        public int $cpuCores,
        public int $memoryMib,
        public int $diskMib,
        public int $ipv4Count,
        public int $ipv6Count,
        public ?int $portSpeedMbps = null,
        public ?int $trafficBytes = null,
        public ResourceLimits $limits = new ResourceLimits,
        public BackupSlots $slots = new BackupSlots,
    ) {}

    public const array INPUT_LIMITS = [
        'cpu_cores' => 'between:1,512',
        'memory_mib' => 'between:128,4194304',
        'disk_gib' => 'between:1,65536',
        'ipv4_count' => 'between:0,64',
        'ipv6_count' => 'between:0,64',
    ];

    /** @param array{cpu_cores: int, memory_mib: int, disk_gib: int, ipv4_count: int, ipv6_count: int} $resources */
    public static function fromResources(array $resources): self
    {
        return new self(
            cpuCores: $resources['cpu_cores'],
            memoryMib: $resources['memory_mib'],
            diskMib: $resources['disk_gib'] * 1024,
            ipv4Count: $resources['ipv4_count'],
            ipv6Count: $resources['ipv6_count'],
        );
    }

    public static function fromPackage(Package $package): self
    {
        return new self(
            cpuCores: $package->cpu_cores,
            memoryMib: $package->memory_mib,
            diskMib: $package->disk_mib,
            ipv4Count: $package->ipv4_count,
            ipv6Count: $package->ipv6_count,
            portSpeedMbps: $package->port_speed_mbps,
            trafficBytes: $package->traffic_bytes,
            limits: ResourceLimits::of($package),
            slots: BackupSlots::of($package),
        );
    }
}
