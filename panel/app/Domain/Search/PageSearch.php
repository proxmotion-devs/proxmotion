<?php

declare(strict_types=1);

namespace App\Domain\Search;

use App\Enums\Permission as P;
use App\Models\User;

final class PageSearch
{
    private const PAGES = [
        'dashboard' => 'Dashboard', 'servers' => 'Servers', 'tasks' => 'Tasks', 'create' => 'Create server',
        'clusters' => 'Clusters', 'locations' => 'Locations', 'pools' => 'IP pools',
        'packages' => 'Packages', 'templates' => 'OS templates', 'apps' => 'Apps',
        'users' => 'Administrators', 'reports' => 'Reports', 'notices' => 'Notifications', 'activity' => 'Activity log', 'drifts' => 'Drift report', 'node-updates' => 'Node updates', 'maintenance-windows' => 'Maintenance windows', 'disks' => 'Physical disks', 'node-pools' => 'Storage pools',
        'network-storages' => 'Network storage', 'san' => 'SAN storage', 'ceph' => 'Ceph', 'server-backups' => 'Server backups', 'backup-jobs' => 'Backup jobs', 'storage-capabilities' => 'Storage capabilities', 'storage' => 'Storage',
        'placements' => 'Placement groups', 'dns' => 'DNS providers', 'firewalls' => 'Firewall rule sets',
        'billing' => 'Billing systems', 'themes' => 'Themes', 'extensions' => 'Extensions', 'devices' => 'Devices', 'energy' => 'Energy', 'updates' => 'Updates', 'panel-backups' => 'Panel backups', 'help' => 'Help',
        'settings' => 'Panel settings', 'settings.servers' => 'Servers', 'settings.backups' => 'Backups',
        'settings.security' => 'Security', 'settings.usage' => 'Usage and quotas',
        'settings.general' => 'General', 'settings.monitoring' => 'Monitoring',
        'settings.notifications' => 'Notifications', 'settings.branding' => 'Branding',
    ];

    /** @return list<array{key:string,label:string,context:?string,rank:int}> */
    public function find(User $admin, string $term): array
    {
        $items = [];
        foreach (self::PAGES as $key => $title) {
            if ($key !== 'themes' && ! self::allowed($admin, $key)) {
                continue;
            }
            $label = (string) __($title);
            $aliases = match ($key) {
                'settings.general' => ['customer maintenance', 'müşteri bakım', 'console', 'konsol', 'drift', 'sapma'],
                'settings.backups' => ['backup', 'yedek', 'panel backup', 'panel yedek'],
                'settings.security' => ['network security', 'ağ güvenliği', '2fa', 'firewall'],
                'create' => ['new server', 'yeni sunucu', 'sunucu oluştur'],
                'themes' => ['theme', 'tema'],
                'network-storages' => ['nfs', 'smb', 'cifs', 'nas'],
                'ceph' => ['osd', 'rbd', 'cephfs', 'monitor', 'placement group'],
                'server-backups' => ['vzdump', 'pbs', 'proxmox backup server', 'verification'],
                'backup-jobs' => ['replication', 'replikasyon', 'overdue', 'schedule', 'zamanlanmış'],
                'storage' => ['disk space', 'capacity', 'full'],
                'storage-capabilities' => ['snapshot', 'linked clone', 'volume chain'],
                'san' => ['iscsi', 'fibre channel', 'nvme-of', 'multipath', 'lun', 'wwid'],
                'devices' => ['device', 'hardware', 'aygıt', 'donanım'],
                'extensions' => ['extension', 'plugin', 'module', 'eklenti'],
                'updates' => ['update', 'güncelle'],
                default => [],
            };
            $rank = 3;
            foreach ([$title, $label, ...$aliases] as $text) {
                $pos = mb_stripos($text, $term);
                if ($pos !== false) {
                    $rank = min($rank, $pos === 0 ? (mb_strlen($text) === mb_strlen($term) ? 0 : 1) : 2);
                }
            }
            if ($rank < 3) {
                $items[] = ['key' => $key, 'label' => $label, 'context' => str_starts_with($key, 'settings.') ? (string) __('Panel settings') : null, 'rank' => $rank];
            }
        }
        usort($items, static fn ($a, $b) => [$a['rank'], $a['label'], $a['key']] <=> [$b['rank'], $b['label'], $b['key']]);

        return array_slice($items, 0, 4);
    }

    /**
     * Pages are offered only to administrators who may open them (docs/adr/0067).
     */
    private static function allowed(User $admin, string $key): bool
    {
        $permission = match (true) {
            in_array($key, ['help', 'notices'], true) => null,
            $key === 'dashboard' => P::DashboardView,
            in_array($key, ['servers', 'tasks', 'server-backups'], true) => P::ServersView,
            $key === 'create' => P::ServersCreate,
            $key === 'clusters' => P::ClustersView,
            $key === 'locations' => P::LocationsView,
            $key === 'pools' => P::IpPoolsView,
            $key === 'packages' => P::PackagesView,
            $key === 'templates' => P::OsTemplatesView,
            $key === 'apps' => P::AppsView,
            $key === 'users' => P::UsersView,
            $key === 'reports' => P::ReportsView,
            $key === 'energy' => P::EnergyView,
            $key === 'extensions', $key === 'devices' => P::ExtensionsView,
            $key === 'activity' => P::AuditView,
            $key === 'drifts' => P::DriftView,
            $key === 'node-updates', $key === 'maintenance-windows', $key === 'disks', $key === 'node-pools', $key === 'network-storages', $key === 'san', $key === 'ceph', $key === 'storage-capabilities', $key === 'storage' => P::NodesView,
            $key === 'placements' => P::PlacementGroupsView,
            $key === 'dns' => P::DnsProvidersView,
            $key === 'firewalls' => P::FirewallRulesetsView,
            $key === 'billing' => P::BillingView,
            $key === 'updates' => P::UpdatesManage,
            $key === 'panel-backups' => P::PanelBackupsView,
            default => P::SettingsView,
        };

        return $permission === null || $admin->hasPermission($permission);
    }
}
