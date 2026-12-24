<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Domain\Backups\BackupSchedules;
use App\Enums\IpVersion;
use App\Models\Server;
use App\Provisioning\BackupSlots;
use App\Provisioning\ResourceChange;
use App\Provisioning\ResourceLimits;
use App\Provisioning\ServerSpec;

/**
 * Every right and limit that applies to a server, with its package's value
 * next to it (docs/adr/0090): resources are copied from the package when the
 * server is created, so a changed one can only be found by comparing, while
 * the reinstall limit and backup schedule follow the package until the server
 * has its own.
 *
 * @phpstan-type Row array{key: string, value: int|float|string|null, package: int|float|string|null, source: 'package'|'custom'}
 */
final class EffectiveLimits
{
    /** Values "Reset to the package" cannot or must not take back: disks never shrink, addresses would be released. */
    private const array KEPT = ['ipv4_count', 'ipv6_count'];

    /**
     * @return array{package: string|null, billing_system: string|null, external_id: string|null, can_reset: bool, rows: list<Row>}
     */
    public static function describe(Server $server): array
    {
        $package = $server->package()->first();
        $own = [
            'cpu_cores' => $server->cpu_cores,
            'memory_mib' => $server->memory_mib,
            'disk_mib' => $server->disk_mib,
            'port_speed_mbps' => $server->port_speed_mbps,
            'traffic_bytes' => $server->traffic_bytes,
            ...ResourceLimits::of($server)->columns(),
            'ipv4_count' => self::addresses($server, IpVersion::V4),
            'ipv6_count' => self::addresses($server, IpVersion::V6),
            ...BackupSlots::of($server)->columns(),
        ];
        $rows = [];
        $canReset = false;

        foreach ($own as $key => $value) {
            $default = $package?->getAttribute($key);
            // Decimal columns come as strings; 1.50 and 1.5 are the same limit.
            $default = $key === 'cpu_limit' && $default !== null ? (float) $default : $default;
            $same = $package !== null && ($value === $default || ($value !== null && $default !== null && (float) $value === (float) $default));
            $rows[] = ['key' => $key, 'value' => $value, 'package' => $default, 'source' => $same ? 'package' : 'custom'];
            $canReset = $canReset || ($package !== null && ! $same && ! in_array($key, self::KEPT, true) && ! ($key === 'disk_mib' && $value > $default));
        }

        $limit = app(ReinstallLimits::class)->limitOf($server);
        $rows[] = [
            'key' => 'reinstall_limit',
            'value' => $limit === null ? null : "{$limit['limit']}/{$limit['period_days']}",
            'package' => $package?->reinstall_limit === null ? null : "{$package->reinstall_limit}/{$package->reinstall_period_days}",
            'source' => $server->reinstall_limit_custom ? 'custom' : 'package',
        ];
        $rows[] = [
            'key' => 'backup_schedule',
            'value' => BackupSchedules::of($server)->value,
            'package' => $package?->backup_schedule->value,
            'source' => $server->backup_schedule !== null ? 'custom' : 'package',
        ];

        return [
            'package' => $package?->name,
            'billing_system' => $server->billingSystem?->name,
            'external_id' => $server->external_id,
            'can_reset' => $canReset,
            'rows' => $rows,
        ];
    }

    /**
     * The package's resources with the server's addresses kept; the disk stays
     * when it is larger (ResourceChanger).
     */
    public static function packageDefaults(Server $server): ?ResourceChange
    {
        $package = $server->package()->first();

        if ($package === null) {
            return null;
        }

        $spec = ServerSpec::fromPackage($package);

        return new ResourceChange(new ServerSpec(
            cpuCores: $spec->cpuCores,
            memoryMib: $spec->memoryMib,
            diskMib: $spec->diskMib,
            ipv4Count: self::addresses($server, IpVersion::V4),
            ipv6Count: self::addresses($server, IpVersion::V6),
            portSpeedMbps: $spec->portSpeedMbps,
            trafficBytes: $spec->trafficBytes,
            limits: $spec->limits,
            slots: $spec->slots,
        ), $package);
    }

    private static function addresses(Server $server, IpVersion $version): int
    {
        return $server->ipAddresses()->whereHas('pool', fn ($query) => $query->where('version', $version))->count();
    }
}
