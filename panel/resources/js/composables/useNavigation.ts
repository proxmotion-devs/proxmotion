import type { AlertItem } from '@/types/dashboard';
import { usePage } from '@inertiajs/vue3';
import { usePermissions } from '@/composables/usePanelContext';
import { index as updates } from '@/routes/admin/updates';
import { index as themes } from '@/routes/admin/themes';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import { dashboard, help } from '@/routes/admin';
import { index as apps } from '@/routes/admin/apps';
import { index as billingSystems } from '@/routes/admin/billing-systems';
import { index as clusters } from '@/routes/admin/clusters';
import { index as dnsProviders } from '@/routes/admin/dns-providers';
import { index as drifts } from '@/routes/admin/drifts';
import { index as firewallRulesets } from '@/routes/admin/firewall-rulesets';
import { index as ipPools } from '@/routes/admin/ip-pools';
import { index as locations } from '@/routes/admin/locations';
import { index as osTemplates } from '@/routes/admin/os-templates';
import { index as packages } from '@/routes/admin/packages';
import { index as placementGroups } from '@/routes/admin/placement-groups';
import { index as reports, show as reportPage } from '@/routes/admin/reports';
import { index as servers } from '@/routes/admin/servers';
import { REPORTS } from '@/lib/reports';
import { SETTINGS_CATEGORIES } from '@/lib/settingsCategories';
import {
    edit as panelSettingsPage,
    index as panelSettings,
} from '@/routes/admin/settings';
import { index as users } from '@/routes/admin/users';
export type NavigationItem = {
    title: string;
    href: { url: string; method: 'get' };
    badge?: string;
    items?: NavigationItem[];
};

/** A labelled part of the menu; titles are English keys. */
export type NavigationGroup = { title: string; items: NavigationItem[] };

/**
 * Main navigation in groups: daily work first, then what is set up once.
 * Every panel user is an administrator (docs/adr/0007). Titles are English
 * keys, translated by the navigation components.
 */
export function useNavigation(): ComputedRef<NavigationGroup[]> {
    const page = usePage();
    const { manageThemes } = usePermissions();
    return computed(() => [
        {
            title: 'Operate',
            items: [
                { title: 'Dashboard', href: dashboard() },
                { title: 'Servers', href: servers() },
                { title: 'Drift report', href: drifts() },
                {
                    title: 'Reports',
                    href: reports(),
                    items: REPORTS.map((report) => ({
                        title: report.title,
                        href: reportPage(report.key),
                    })),
                },
            ],
        },
        {
            title: 'Infrastructure',
            items: [
                { title: 'Locations', href: locations() },
                { title: 'Clusters', href: clusters() },
                { title: 'IP pools', href: ipPools() },
                {
                    title: 'Placement groups',
                    href: placementGroups(),
                },
                { title: 'DNS providers', href: dnsProviders() },
            ],
        },
        {
            title: 'Catalog',
            items: [
                { title: 'OS templates', href: osTemplates() },
                { title: 'Packages', href: packages() },
                {
                    title: 'Firewall rule sets',
                    href: firewallRulesets(),
                },
                { title: 'Apps', href: apps() },
            ],
        },
        {
            title: 'Administration',
            items: [
                {
                    title: 'Billing systems',
                    href: billingSystems(),
                },
                { title: 'Administrators', href: users() },
            ],
        },
        {
            title: 'Panel',
            items: [
                ...(manageThemes.value
                    ? [{ title: 'Themes', href: themes() }]
                    : []),
                {
                    title: 'Updates',
                    href: updates(),
                    badge: (page.props.alerts as AlertItem[] | undefined)?.some(
                        (alert) =>
                            alert.key === 'panel-update' && !alert.dismissed,
                    )
                        ? 'New'
                        : undefined,
                },
                {
                    title: 'Panel settings',
                    href: panelSettings(),
                    items: SETTINGS_CATEGORIES.map((category) => ({
                        title: category.title,
                        href: panelSettingsPage(category.key),
                    })),
                },
                { title: 'Help', href: help() },
            ],
        },
    ]);
}
