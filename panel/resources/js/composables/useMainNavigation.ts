import {
    AppWindow,
    Download,
    ChartColumn,
    Boxes,
    Disc3,
    Globe,
    KeyRound,
    LayoutDashboard,
    LayoutGrid,
    LifeBuoy,
    MapPin,
    Network,
    Package,
    Palette,
    Server,
    Settings,
    Shield,
    TriangleAlert,
    Users,
} from '@lucide/vue';
import type { AlertItem } from '@/types/dashboard';
import { usePage } from '@inertiajs/vue3';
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
import type { NavItem } from '@/types';

/** A labelled part of the menu; titles are English keys. */
export type NavGroup = { title: string; items: NavItem[] };

/**
 * Main navigation in groups: daily work first, then what is set up once.
 * Every panel user is an administrator (docs/adr/0007). Titles are English
 * keys, translated by the navigation components.
 */
export function useMainNavigationGroups(): ComputedRef<NavGroup[]> {
    const page = usePage();
    return computed(() => [
        {
            title: 'Operate',
            items: [
                { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
                { title: 'Servers', href: servers(), icon: Server },
                { title: 'Drift report', href: drifts(), icon: TriangleAlert },
                {
                    title: 'Reports',
                    href: reports(),
                    icon: ChartColumn,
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
                { title: 'Locations', href: locations(), icon: MapPin },
                { title: 'Clusters', href: clusters(), icon: Boxes },
                { title: 'IP pools', href: ipPools(), icon: Network },
                {
                    title: 'Placement groups',
                    href: placementGroups(),
                    icon: LayoutDashboard,
                },
                { title: 'DNS providers', href: dnsProviders(), icon: Globe },
            ],
        },
        {
            title: 'Catalog',
            items: [
                { title: 'OS templates', href: osTemplates(), icon: Disc3 },
                { title: 'Packages', href: packages(), icon: Package },
                {
                    title: 'Firewall rule sets',
                    href: firewallRulesets(),
                    icon: Shield,
                },
                { title: 'Apps', href: apps(), icon: AppWindow },
            ],
        },
        {
            title: 'Administration',
            items: [
                {
                    title: 'Billing systems',
                    href: billingSystems(),
                    icon: KeyRound,
                },
                { title: 'Administrators', href: users(), icon: Users },
            ],
        },
        {
            title: 'Panel',
            items: [
                ...(page.props.manageThemes
                    ? [{ title: 'Themes', href: themes(), icon: Palette }]
                    : []),
                {
                    title: 'Updates',
                    href: updates(),
                    icon: Download,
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
                    icon: Settings,
                    items: SETTINGS_CATEGORIES.map((category) => ({
                        title: category.title,
                        href: panelSettingsPage(category.key),
                    })),
                },
                { title: 'Help', href: help(), icon: LifeBuoy },
            ],
        },
    ]);
}

/** The same pages as one list, for the top bar of the header layout. */
export function useMainNavigation(): ComputedRef<NavItem[]> {
    const groups = useMainNavigationGroups();

    return computed(() => groups.value.flatMap((group) => group.items));
}
