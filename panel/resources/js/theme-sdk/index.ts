/**
 * Public source contracts for panel themes (ADR 0064).
 * Keep this entry point independent of views and free of initialization.
 */
export { useServerStats } from '@/composables/useServerStats';
export type {
    ServerStats,
    ServerDiskUsage,
    ServerStatsPoint,
} from '@/types/admin';
export { useServerPower } from '@/composables/useServerPower';
export type {
    ServerPower,
    PowerOption,
    PowerTarget,
} from '@/composables/useServerPower';
export { useDashboard } from '@/screens/admin/Dashboard';
export { useServerDetails } from '@/screens/admin/servers/Show';
export type { Tab as ServerTab } from '@/screens/admin/servers/Show';
export type { Props as DashboardProps } from '@/screens/admin/Dashboard';
export type { Props as ServerDetailsProps } from '@/screens/admin/servers/Show';
export type { Branding } from '@/types/ui';
export type { AlertItem, DashboardRange } from '@/types/dashboard';
export type { PowerAction, ServerStatus } from '@/types/admin';
export type { SearchGroup } from '@/lib/globalSearch';
export type { Appearance, ResolvedAppearance } from '@/types/ui';
export type { StaffIdentity } from '@/composables/usePanelContext';
export {
    useAuth,
    useBranding,
    usePermissions,
} from '@/composables/usePanelContext';
export { useLocale } from '@/composables/useLocale';
export { useAppearance } from './appearance';

export { useNavigation } from '@/composables/useNavigation';
export type {
    NavigationItem,
    NavigationGroup,
} from '@/composables/useNavigation';
export { useServerQuickFind as useGlobalSearch } from '@/composables/useServerQuickFind';
export type { SearchResultGroup } from '@/composables/useServerQuickFind';
export type { SearchOption } from '@/lib/globalSearch';
export { useAdminAlerts } from '@/composables/useAdminAlerts';
export { ALERT_LABELS, detailKey as alertDetailKey } from '@/lib/alerts';
