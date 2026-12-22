import {
    Activity,
    AppWindow,
    CircleAlert,
    DatabaseBackup,
    Download,
    ChartColumn,
    CloudUpload,
    Boxes,
    Disc3,
    Globe,
    HeartPulse,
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
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import type { NavItem } from '@/types';
import { useNavigation } from './useNavigation';

export type NavGroup = { title: string; items: NavItem[] };

const icons: Record<string, NavItem['icon']> = {
    Dashboard: LayoutGrid,
    Servers: Server,
    'Drift report': TriangleAlert,
    Reports: ChartColumn,
    Errors: CircleAlert,
    'System health': HeartPulse,
    'Activity log': Activity,
    Locations: MapPin,
    Clusters: Boxes,
    'IP pools': Network,
    'Placement groups': LayoutDashboard,
    'DNS providers': Globe,
    'OS templates': Disc3,
    Packages: Package,
    'Firewall rule sets': Shield,
    Apps: AppWindow,
    'Billing systems': KeyRound,
    'Backup targets': CloudUpload,
    Administrators: Users,
    Themes: Palette,
    Updates: Download,
    'Panel backups': DatabaseBackup,
    'Panel settings': Settings,
    Help: LifeBuoy,
};

export function useMainNavigationGroups(
    source = useNavigation(),
): ComputedRef<NavGroup[]> {
    return computed(() =>
        source.value.map((group) => ({
            title: group.title,
            items: group.items.map((item) => ({
                ...item,
                icon: icons[item.title],
            })),
        })),
    );
}

/** The same pages as one list, for the top bar of the header layout. */
export function useMainNavigation(
    source = useNavigation(),
): ComputedRef<NavItem[]> {
    const groups = useMainNavigationGroups(source);

    return computed(() => groups.value.flatMap((group) => group.items));
}
