import type {
    DashboardProps,
    ServerDetailsProps,
    PowerAction,
    ServerStatus,
    DashboardRange,
    Branding,
    AlertItem,
    SearchGroup,
} from '@proxmotion/theme-sdk';
import { expect, expectTypeOf, it, vi, afterEach } from 'vite-plus/test';

afterEach(() => vi.restoreAllMocks());

it('exposes the documented runtime exports without starting work at runtime', async () => {
    const media = vi.spyOn(window, 'matchMedia');
    const request = vi.spyOn(window, 'fetch');
    const sdk = await import('@proxmotion/theme-sdk');
    expect(media).not.toHaveBeenCalled();
    expect(request).not.toHaveBeenCalled();
    expect(Object.keys(sdk).sort()).toEqual([
        'ALERT_LABELS',
        'alertDetailKey',
        'useAdminAlerts',
        'useAppearance',
        'useAuth',
        'useBranding',
        'useBulkTermination',
        'useDashboard',
        'useDataTable',
        'useFormatters',
        'useGlobalSearch',
        'useLocale',
        'useLocationEditor',
        'useNavigation',
        'usePagination',
        'usePermissions',
        'useServerDetails',
        'useServerList',
        'useServerPower',
        'useServerStats',
    ]);
});

it('exposes the contracts used by custom views', () => {
    expectTypeOf<DashboardProps['range']>().toEqualTypeOf<DashboardRange>();
    expectTypeOf<
        ServerDetailsProps['server']['status']
    >().toEqualTypeOf<ServerStatus>();
    expectTypeOf<
        ServerDetailsProps['server']['uuid']
    >().toEqualTypeOf<string>();
    expectTypeOf<Branding['logo_url']>().toEqualTypeOf<string | null>();
    expectTypeOf<PowerAction>().toEqualTypeOf<
        'start' | 'shutdown' | 'stop' | 'reboot'
    >();
    expectTypeOf<AlertItem['key']>().toExtend<string>();
    expectTypeOf<
        Extract<SearchGroup, { type: 'server' }>['items'][number]['status']
    >().toEqualTypeOf<ServerStatus>();
});
