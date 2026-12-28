<?php

declare(strict_types=1);

namespace App\Proxmox\Data;

/**
 * The parts of Proxmox's Ceph answers the panel keeps (docs/adr/0106). Only
 * named fields are taken: addresses, host names with their domain, process
 * details and settings of modules are left out.
 */
final class CephDetails
{
    private const int MAX_OSDS = 10000;

    /**
     * Figures of GET /cluster/ceph/status.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function figures(array $data): array
    {
        $pg = self::map($data['pgmap'] ?? null);
        // Releases before Nautilus nest the figures one level deeper.
        $osd = self::map(self::map($data['osdmap'] ?? null)['osdmap'] ?? $data['osdmap'] ?? null);

        $states = [];
        foreach (self::rows($pg['pgs_by_state'] ?? null) as $row) {
            if (($name = self::text($row['state_name'] ?? null)) !== null) {
                $states[] = ['name' => $name, 'count' => self::number($row['count'] ?? null) ?? 0];
            }
        }

        $figures = [
            'osds' => self::number($osd['num_osds'] ?? null),
            'osds_up' => self::number($osd['num_up_osds'] ?? null),
            'osds_in' => self::number($osd['num_in_osds'] ?? null),
            'pgs' => self::number($pg['num_pgs'] ?? null),
            'pg_states' => $states,
        ];
        // Ceph leaves a figure out while it is zero.
        foreach (['bytes_total', 'bytes_used', 'bytes_avail', 'num_objects'] as $key) {
            $figures[$key] = self::number($pg[$key] ?? null);
        }
        foreach (['degraded_objects', 'misplaced_objects', 'unfound_objects', 'recovering_bytes_per_sec', 'read_bytes_sec', 'write_bytes_sec', 'read_op_per_sec', 'write_op_per_sec'] as $key) {
            $figures[$key] = self::number($pg[$key] ?? null) ?? 0;
        }
        foreach (['degraded_ratio', 'misplaced_ratio'] as $key) {
            $figures[$key] = is_numeric($pg[$key] ?? null) ? round((float) $pg[$key], 6) : 0;
        }

        return $figures;
    }

    /**
     * The OSDs in the tree of GET /nodes/{node}/ceph/osd, whatever levels it has.
     *
     * @return list<array<string, mixed>>
     */
    public static function osds(mixed $data): array
    {
        $osds = [];
        $open = [self::map(self::map($data)['root'] ?? null)];

        while ($open !== [] && count($osds) < self::MAX_OSDS) {
            $item = array_pop($open);
            array_push($open, ...self::rows($item['children'] ?? null));

            if (($item['type'] ?? null) !== 'osd' || ($id = self::number($item['id'] ?? null)) === null) {
                continue;
            }

            // One OSD appears once, also when several CRUSH roots hold it.
            $osds[$id] = [
                'id' => $id,
                'host' => self::text($item['host'] ?? null),
                'class' => self::text($item['device_class'] ?? null),
                'up' => ($item['status'] ?? null) === 'up',
                'in' => (float) (is_numeric($item['in'] ?? null) ? $item['in'] : 0) > 0,
                'used_bytes' => self::number($item['bytes_used'] ?? null),
                'total_bytes' => self::number($item['total_space'] ?? null),
                'pgs' => self::number($item['pgs'] ?? null),
                'latency_ms' => self::number($item['commit_latency_ms'] ?? null),
                'version' => self::text($item['ceph_version_short'] ?? null),
            ];
        }
        ksort($osds);

        return array_values($osds);
    }

    /** @return list<array<string, mixed>> */
    public static function pools(mixed $data): array
    {
        return array_map(fn (array $pool): array => [
            'name' => self::text($pool['pool_name'] ?? null) ?? '?',
            'type' => self::text($pool['type'] ?? null),
            'size' => self::number($pool['size'] ?? null),
            'min_size' => self::number($pool['min_size'] ?? null),
            'pgs' => self::number($pool['pg_num'] ?? null),
            'pgs_final' => self::number($pool['pg_num_final'] ?? null),
            'autoscale' => self::text($pool['pg_autoscale_mode'] ?? null),
            'rule' => self::text($pool['crush_rule_name'] ?? null),
            'used_bytes' => self::number($pool['bytes_used'] ?? null),
            'used_ratio' => is_numeric($pool['percent_used'] ?? null) ? round((float) $pool['percent_used'], 6) : null,
            'applications' => array_map(strval(...), array_keys(self::map($pool['application_metadata'] ?? null))),
        ], self::rows($data));
    }

    /**
     * Monitors, managers and metadata servers.
     *
     * @return list<array<string, mixed>>
     */
    public static function daemons(string $kind, mixed $data): array
    {
        return array_map(fn (array $daemon): array => [
            'kind' => $kind,
            'name' => self::text($daemon['name'] ?? null) ?? '?',
            'host' => self::text($daemon['host'] ?? null),
            'state' => self::text($daemon['state'] ?? null) ?? 'unknown',
            'quorum' => $kind === 'mon' ? (bool) ($daemon['quorum'] ?? false) : null,
            'version' => self::text($daemon['ceph_version_short'] ?? null),
        ], self::rows($data));
    }

    /** @return list<array<string, mixed>> */
    public static function fileSystems(mixed $data): array
    {
        return array_map(fn (array $fs): array => [
            'name' => self::text($fs['name'] ?? null) ?? '?',
            'metadata_pool' => self::text($fs['metadata_pool'] ?? null),
            'data_pool' => self::text($fs['data_pool'] ?? null),
        ], self::rows($data));
    }

    /**
     * The flags that are set, e.g. noout.
     *
     * @return list<string>
     */
    public static function flags(mixed $data): array
    {
        return array_values(array_filter(array_map(
            fn (array $flag): ?string => in_array($flag['value'] ?? null, [1, '1', true], true) ? self::text($flag['name'] ?? null) : null,
            self::rows($data),
        )));
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(self::map($value), is_array(...)));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, 255) : null;
    }

    private static function number(mixed $value): ?int
    {
        return is_numeric($value) && (float) $value >= 0 && (float) $value < PHP_INT_MAX ? (int) round((float) $value) : null;
    }
}
