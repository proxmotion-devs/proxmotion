import {
    Activity,
    Zap,
    Bell,
    AppWindow,
    CircleAlert,
    Cpu,
    CalendarClock,
    DatabaseBackup,
    Download,
    ChartColumn,
    Boxes,
    Disc3,
    Globe,
    HardDrive,
    HeartPulse,
    KeyRound,
    LayoutDashboard,
    LayoutGrid,
    LifeBuoy,
    ListChecks,
    MapPin,
    Network,
    Palette,
    Puzzle,
    PackageCheck,
    Package,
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
    'Server backups': DatabaseBackup,
    'Backup jobs': CalendarClock,
    Tasks: ListChecks,
    'Drift report': TriangleAlert,
    'Node updates': PackageCheck,
    Reports: ChartColumn,
    Errors: CircleAlert,
    'System health': HeartPulse,
    Notifications: Bell,
    'Activity log': Activity,
    Locations: MapPin,
    Clusters: Boxes,
    Storage: HardDrive,
    'IP pools': Network,
    'Placement groups': LayoutDashboard,
    'DNS providers': Globe,
    'OS templates': Disc3,
    Packages: Package,
    'Firewall rule sets': Shield,
    Apps: AppWindow,
    'Billing systems': KeyRound,
    Administrators: Users,
    Updates: Download,
    Backups: DatabaseBackup,
    Themes: Palette,
    Extensions: Puzzle,
    Devices: Cpu,
    Energy: Zap,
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
                icon: group.title === 'Modules' ? Puzzle : icons[item.title],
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
