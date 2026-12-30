import type { AlertItem } from '@/types/dashboard';
import type { SharedModule } from '@/types/navigation';
import { usePage } from '@inertiajs/vue3';
import { usePermissions } from '@/composables/usePanelContext';
import { index as updates } from '@/routes/admin/updates';
import { index as backupTargets } from '@/routes/admin/backup-targets';
import { index as storage } from '@/routes/admin/storage';
import { index as nodeDisks } from '@/routes/admin/node-disks';
import { index as nodePools } from '@/routes/admin/node-pools';
import { index as networkStorages } from '@/routes/admin/network-storages';
import { index as san } from '@/routes/admin/san';
import { index as ceph } from '@/routes/admin/ceph';
import { index as storageCapabilities } from '@/routes/admin/storage-capabilities';
import { index as backupJobs } from '@/routes/admin/backup-jobs';
import { index as serverBackups } from '@/routes/admin/server-backups';
import { index as panelBackups } from '@/routes/admin/panel-backups';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import { systemHealth } from '@/routes/admin';
import { dashboard, help } from '@/routes/admin';
import { index as apps } from '@/routes/admin/apps';
import { index as billingSystems } from '@/routes/admin/billing-systems';
import { index as clusters } from '@/routes/admin/clusters';
import { index as dnsProviders } from '@/routes/admin/dns-providers';
import { index as drifts } from '@/routes/admin/drifts';
import { index as nodeUpdates } from '@/routes/admin/node-updates';
import { index as firewallRulesets } from '@/routes/admin/firewall-rulesets';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as locations } from '@/routes/admin/locations';
import { index as osTemplates } from '@/routes/admin/os-templates';
import { index as packages } from '@/routes/admin/packages';
import { index as placementGroups } from '@/routes/admin/placement-groups';
import { index as notices } from '@/routes/admin/notices';
import { index as tasks } from '@/routes/admin/tasks';
import { index as activity } from '@/routes/admin/activity';
import { index as errors } from '@/routes/admin/errors';
import { index as reports, show as reportPage } from '@/routes/admin/reports';
import { index as servers } from '@/routes/admin/servers';
import { REPORTS } from '@/lib/reports';
import { SETTINGS_CATEGORIES } from '@/lib/settingsCategories';
import {
    edit as panelSettingsPage,
    index as panelSettings,
} from '@/routes/admin/settings';
import { index as users } from '@/routes/admin/users';
import { index as devices } from '@/routes/admin/devices';
import { index as energy } from '@/routes/admin/energy';
import { index as extensions } from '@/routes/admin/extensions';
import { index as themes } from '@/routes/admin/themes';
export type NavigationItem = {
    title: string;
    /** Permission value the page needs; the item is hidden without it. */
    permission?: string;
    href: { url: string; method: 'get' };
    badge?: string;
    /** Third-party label already in the reader's language; shown as plain text. */
    literal?: boolean;
    items?: NavigationItem[];
};

/** A labelled part of the menu; titles are English keys. */
export type NavigationGroup = { title: string; items: NavigationItem[] };

/**
 * Main navigation in groups: daily work first, then what is set up once.
 * Pages the administrator has no permission for are left out (visibility
 * only, docs/adr/0067). Titles are English keys, translated by the
 * navigation components.
 */
export function useNavigation(): ComputedRef<NavigationGroup[]> {
    const page = usePage();
    const { can, manageThemes } = usePermissions();
    // The server also checks its theme administrator list and sign-in requirements.
    const allowed = (item: NavigationItem) =>
        item.permission === 'themes.manage'
            ? manageThemes.value
            : item.permission === undefined || can(item.permission);

    return computed(() =>
        groups()
            .map((group) => ({
                title: group.title,
                items: group.items.filter(allowed).flatMap((item) => {
                    if (item.items === undefined) return [item];
                    const items = item.items.filter(allowed);

                    // Its own page is the first one the administrator may open.
                    return items.length === 0
                        ? []
                        : item.permission === undefined
                          ? [{ ...item, href: items[0].href, items }]
                          : [{ ...item, items }];
                }),
            }))
            .filter((group) => group.items.length > 0),
    );

    function groups(): NavigationGroup[] {
        return [
            {
                title: 'Operate',
                items: [
                    {
                        title: 'Dashboard',
                        href: dashboard(),
                        permission: 'dashboard.view',
                    },
                    {
                        title: 'Servers',
                        href: servers(),
                        permission: 'servers.view',
                    },
                    {
                        title: 'Server backups',
                        href: serverBackups(),
                        permission: 'servers.view',
                    },
                    {
                        title: 'Backup jobs',
                        href: backupJobs(),
                        permission: 'nodes.view',
                    },
                    {
                        title: 'Tasks',
                        href: tasks(),
                        permission: 'servers.view',
                    },
                    {
                        title: 'Reports',
                        href: reports(),
                        permission: 'reports.view',
                        items: REPORTS.map((report) => ({
                            title: report.title,
                            href: reportPage(report.key),
                            permission:
                                report.key === 'energy'
                                    ? 'energy.view'
                                    : undefined,
                        })),
                    },
                ],
            },
            {
                title: 'Infrastructure',
                items: [
                    {
                        title: 'Clusters',
                        href: clusters(),
                        permission: 'clusters.view',
                    },
                    {
                        title: 'Node updates',
                        href: nodeUpdates(),
                        permission: 'nodes.view',
                    },
                    {
                        title: 'Storage',
                        href: storage(),
                        permission: 'nodes.view',
                        items: [
                            {
                                title: 'All storages',
                                href: storage(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'Physical disks',
                                href: nodeDisks(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'Storage pools',
                                href: nodePools(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'Network storage',
                                href: networkStorages(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'SAN storage',
                                href: san(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'Ceph',
                                href: ceph(),
                                permission: 'nodes.view',
                            },
                            {
                                title: 'Storage capabilities',
                                href: storageCapabilities(),
                                permission: 'nodes.view',
                            },
                        ],
                    },
                    {
                        title: 'Locations',
                        href: locations(),
                        permission: 'locations.view',
                    },
                    {
                        title: 'Placement groups',
                        href: placementGroups(),
                        permission: 'placement_groups.view',
                    },
                    {
                        title: 'IP pools',
                        href: ipPools(),
                        permission: 'ip_pools.view',
                    },
                    {
                        title: 'DNS providers',
                        href: dnsProviders(),
                        permission: 'dns_providers.view',
                    },
                ],
            },
            {
                title: 'Catalog',
                items: [
                    {
                        title: 'Packages',
                        href: packages(),
                        permission: 'packages.view',
                    },
                    {
                        title: 'OS templates',
                        href: osTemplates(),
                        permission: 'os_templates.view',
                    },
                    { title: 'Apps', href: apps(), permission: 'apps.view' },
                    {
                        title: 'Firewall rule sets',
                        href: firewallRulesets(),
                        permission: 'firewall_rulesets.view',
                    },
                ],
            },
            {
                title: 'Monitoring',
                items: [
                    { title: 'Notifications', href: notices() },
                    {
                        title: 'Energy',
                        href: energy(),
                        permission: 'energy.view',
                    },
                    {
                        title: 'Errors',
                        href: errors(),
                        permission: 'errors.view',
                    },
                    {
                        title: 'System health',
                        href: systemHealth(),
                        permission: 'system_health.view',
                    },
                    {
                        title: 'Drift report',
                        href: drifts(),
                        permission: 'drift.view',
                    },
                    {
                        title: 'Activity log',
                        href: activity(),
                        permission: 'audit.view',
                    },
                ],
            },
            {
                title: 'Administration',
                items: [
                    {
                        title: 'Billing systems',
                        href: billingSystems(),
                        permission: 'billing.view',
                    },
                    {
                        title: 'Administrators',
                        href: users(),
                        permission: 'users.view',
                    },
                    {
                        title: 'Panel settings',
                        href: panelSettings(),
                        permission: 'settings.view',
                        items: SETTINGS_CATEGORIES.map((category) => ({
                            title: category.title,
                            href: panelSettingsPage(category.key),
                        })),
                    },
                    {
                        title: 'Backups',
                        href: panelBackups(),
                        items: [
                            {
                                title: 'Panel backups',
                                href: panelBackups(),
                                permission: 'panel_backups.view',
                            },
                            {
                                title: 'Backup targets',
                                href: backupTargets(),
                                permission: 'backup_targets.view',
                            },
                        ],
                    },
                    {
                        title: 'Themes',
                        href: themes(),
                        permission: 'themes.manage',
                    },
                    {
                        title: 'Extensions',
                        href: extensions(),
                        permission: 'extensions.view',
                    },
                    {
                        title: 'Devices',
                        href: devices(),
                        permission: 'extensions.view',
                    },
                    {
                        title: 'Updates',
                        href: updates(),
                        permission: 'updates.manage',
                        badge: (
                            page.props.alerts as AlertItem[] | undefined
                        )?.some(
                            (alert) =>
                                alert.key === 'panel-update' &&
                                !alert.dismissed,
                        )
                            ? 'New'
                            : undefined,
                    },
                    { title: 'Help', href: help() },
                ],
            },
            {
                title: 'Modules',
                items: moduleItems(),
            },
        ];
    }

    function moduleItems(): NavigationItem[] {
        const modules = Array.isArray(page.props.modules)
            ? (page.props.modules as SharedModule[])
            : [];

        return modules
            .filter(
                (module) =>
                    Array.isArray(module.pages) && module.pages.length > 0,
            )
            .map((module) => ({
                title: module.name,
                href: { url: module.pages[0].href, method: 'get' as const },
                literal: true,
                ...(module.pages.length > 1
                    ? {
                          items: module.pages.map((entry) => ({
                              title: entry.title,
                              href: {
                                  url: entry.href,
                                  method: 'get' as const,
                              },
                              literal: true,
                          })),
                      }
                    : {}),
            }));
    }
}
