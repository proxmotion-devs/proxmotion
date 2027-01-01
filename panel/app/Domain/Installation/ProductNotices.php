<?php

declare(strict_types=1);

namespace App\Domain\Installation;

use App\Enums\Permission;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** Public product bulletins. No tenant names or versions are sent to the feed. */
final class ProductNotices
{
    // family, component, fixed public keyword, node packages, lifecycle identifier
    public const PRODUCTS = [
        'pve' => ['Proxmox VE', 'Proxmox VE', 'Proxmox', ['pve-manager', 'pve-cluster', 'pve-firewall', 'qemu-server'], 'proxmox-ve'],
        'kernel' => ['Proxmox VE', 'Linux kernel', 'Linux kernel', [], null],
        'qemu' => ['Proxmox VE', 'QEMU', 'QEMU', ['pve-qemu-kvm'], null],
        'virtio' => ['Proxmox VE', 'VirtIO', 'virtio', [], null],
        'lxc' => ['Proxmox VE', 'LXC', 'LXC', ['lxc-pve', 'pve-container'], null],
        'ceph' => ['Proxmox VE', 'Ceph', 'Ceph', ['ceph', 'ceph-common'], 'ceph'],
        'zfs' => ['Proxmox VE', 'OpenZFS', 'OpenZFS', ['zfsutils-linux'], null],
        'debian' => ['Linux', 'Debian', 'Debian', [], 'debian'],
        'ubuntu' => ['Linux', 'Ubuntu', 'Ubuntu', [], 'ubuntu'],
        'rhel' => ['Linux', 'Red Hat Enterprise Linux', 'Red Hat Enterprise Linux', [], 'rhel'],
        'windows' => ['Windows', 'Windows Server', 'Windows Server', [], 'windows-server'],
        'windows-client' => ['Windows', 'Windows', 'Microsoft Windows', [], 'windows'],
        'freebsd' => ['BSD', 'FreeBSD', 'FreeBSD', [], 'freebsd'],
        'openbsd' => ['BSD', 'OpenBSD', 'OpenBSD', [], 'openbsd'],
        'netbsd' => ['BSD', 'NetBSD', 'NetBSD', [], 'netbsd'],
        'cpanel' => ['Hosting', 'cPanel & WHM', 'cPanel', [], null],
        'php' => ['PHP', 'PHP runtime', 'PHP', [], 'php'],
        'mariadb' => ['MariaDB', 'MariaDB Server', 'MariaDB', [], 'mariadb'],
        'mysql' => ['MySQL', 'MySQL Server', 'MySQL Server', [], 'mysql'],
        'nodejs' => ['Node.js', 'Node.js runtime', 'Node.js', [], 'nodejs'],
        'docker' => ['Docker', 'Docker Engine', 'Docker Engine', [], 'docker-engine'],
        'redis' => ['Redis', 'Redis Server', 'Redis', [], 'redis'],
        'nginx' => ['nginx', 'NGINX OSS', 'nginx', [], 'nginx'],
        'plesk' => ['Hosting', 'Plesk', 'Plesk', [], 'plesk'],
    ];

    public static function refresh(string $key, ComponentFeed $feed): void
    {
        $product = self::PRODUCTS[$key] ?? throw new RuntimeException;
        $cache = 'product-notices:'.$key;
        $old = Cache::get($cache, []);
        try {
            $end = now('UTC')->startOfMinute();
            $from = $end->copy()->subDays(30)->format('Y-m-d\TH:i:s.000');
            $to = $end->format('Y-m-d\TH:i:s.000');
            $data = $feed->nvd($product[2], $from, $to, 0, 20);
            $total = $data->totalResults ?? null;
            if (! is_int($total) || $total < 0) {
                throw new RuntimeException;
            }
            if ($total > 20) {
                $data = $feed->nvd($product[2], $from, $to, $total - 20, 20);
            }
            if (! is_array($data->vulnerabilities ?? null) || ($total > 0 && ! $data->vulnerabilities)) {
                throw new RuntimeException;
            }
            $rows = [];
            foreach ($data->vulnerabilities as $item) {
                $cve = $item->cve ?? null;
                $id = $cve->id ?? '';
                if (! is_string($id) || ! preg_match('/\ACVE-\d{4}-\d{4,12}\z/', $id) || ($cve->vulnStatus ?? null) === 'Rejected' || ($key === 'nginx' && $id === 'CVE-2025-1695')) {
                    continue;
                }
                $text = '';
                foreach ($cve->descriptions ?? [] as $description) {
                    if (($description->lang ?? null) === 'en' && is_string($description->value ?? null)) {
                        $text = mb_substr($description->value, 0, 800);
                        break;
                    }
                }
                $metric = $cve->metrics->cvssMetricV40[0] ?? $cve->metrics->cvssMetricV31[0] ?? $cve->metrics->cvssMetricV30[0] ?? null;
                $severity = strtolower((string) ($metric->cvssData->baseSeverity ?? 'unknown'));
                $ranges = [];
                foreach ($cve->configurations ?? [] as $configuration) {
                    foreach ($configuration->nodes ?? [] as $node) {
                        foreach ($node->cpeMatch ?? [] as $match) {
                            if (($match->vulnerable ?? false) !== true || ! is_string($match->criteria ?? null)) {
                                continue;
                            }
                            $parts = explode(':', $match->criteria);
                            if (count($parts) < 6) {
                                continue;
                            }
                            $low = $match->versionStartIncluding ?? $match->versionStartExcluding ?? null;
                            $high = $match->versionEndExcluding ?? $match->versionEndIncluding ?? null;
                            $range = $parts[3].'/'.$parts[4].' '.($low !== null ? (isset($match->versionStartIncluding) ? '≥ ' : '> ').$low.' ' : '').($high !== null ? (isset($match->versionEndExcluding) ? '< ' : '≤ ').$high : ($parts[5] === '*' ? '' : $parts[5]));
                            $ranges[] = mb_substr(trim($range), 0, 150);
                            if (count($ranges) >= 10) {
                                break 3;
                            }
                        }
                    }
                }
                $rows[] = ['id' => $id, 'summary' => $text, 'published' => substr((string) ($cve->published ?? ''), 0, 10),
                    'severity' => in_array($severity, ['critical', 'high', 'medium', 'low'], true) ? $severity : 'unknown', 'ranges' => array_values(array_unique($ranges))];
            }
            $series = $old['series'] ?? [];
            if ($product[4] !== null) {
                try {
                    $series = Cache::remember('notice-series:'.$key, 21600, static function () use ($feed, $product): array {
                        $releases = $feed->lifecycle($product[4])->result->releases ?? [];
                        $list = [];
                        foreach ($releases as $release) {
                            if (! is_string($release->latest->name ?? null)) {
                                continue;
                            }
                            $list[] = ['branch' => mb_substr((string) $release->name, 0, 40), 'latest' => mb_substr($release->latest->name, 0, 60), 'date' => substr((string) ($release->latest->date ?? ''), 0, 10)];
                            if (count($list) === 8) {
                                break;
                            }
                        }

                        return $list;
                    });
                } catch (Throwable) {/* Keep the last series when the independent lifecycle feed fails. */
                }
            }
            Cache::put($cache, ['checked' => now()->toIso8601String(), 'failed' => false, 'items' => array_reverse($rows), 'total' => $total, 'series' => $series], 86400 * 7);
        } catch (Throwable) {
            Cache::put($cache, [...$old, 'failed' => true], 86400 * 7);
        }
    }

    /** @return list<array<string,mixed>> */
    public static function page(User $user): array
    {
        $nodes = $user->hasPermission(Permission::NodesView) ? Node::query()->inScope()->with('packageReport:id,node_id,installed,updates')->get(['id', 'name', 'system']) : [];
        $result = [];
        $data = Cache::many(array_map(fn (string $key): string => 'product-notices:'.$key, array_keys(self::PRODUCTS)));
        foreach (self::PRODUCTS as $key => [$family,$title,$keyword,$packages]) {
            $inventory = [];
            foreach ($nodes as $node) {
                if ($key === 'kernel' && is_string($node->system['kernel'] ?? null)) {
                    $inventory[] = ['node' => $node->name, 'package' => 'kernel', 'version' => $node->system['kernel'], 'candidate' => null];
                }
                $report = $node->packageReport;
                foreach ($packages as $package) {
                    if (! isset($report->installed[$package])) {
                        continue;
                    }
                    $update = array_find($report->updates ?? [], fn (array $update): bool => $update['name'] === $package);
                    $inventory[] = ['node' => $node->name, 'package' => $package, 'version' => $report->installed[$package], 'candidate' => $update['to'] ?? null];
                }
            }
            $result[] = ['key' => $key, 'family' => $family, 'title' => $title, 'inventory' => $inventory, 'items' => [], 'series' => [], 'checked' => null, 'failed' => false, 'total' => null, ...($data['product-notices:'.$key] ?? [])];
        }

        return $result;
    }
}
