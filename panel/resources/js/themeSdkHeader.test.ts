import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import {
    useGlobalSearch,
    useAdminAlerts,
    useNavigation,
    type AlertItem,
} from '@proxmotion/theme-sdk';

const props = reactive({
    auth: { user: { permissions: [] as string[] } },
    manageThemes: false,
    alerts: [] as AlertItem[],
});
const visit = vi.fn();
const post = vi.fn();
const restore = vi.fn();
const unsubscribe = vi.fn();
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props }),
    router: {
        on: () => unsubscribe,
        visit: (...args: unknown[]) => visit(...args),
        post: (...args: unknown[]) => post(...args),
        delete: (...args: unknown[]) => restore(...args),
    },
}));

function header() {
    const setupHeader = () => ({
        menu: useNavigation(),
        ...useGlobalSearch(),
        alerts: useAdminAlerts(),
    });
    let controller!: ReturnType<typeof setupHeader>;
    const wrapper = mount({
        setup() {
            controller = setupHeader();
            return controller;
        },
        template: '<header><input v-model="query"></header>',
    });
    return { wrapper, ...controller };
}
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    props.alerts = [];
    props.auth.user.permissions = [];
    props.manageThemes = false;
});

it('shows Themes under Administration only when the panel grants theme management', () => {
    const view = header();
    const themes = () =>
        view.menu.value
            .find((group) => group.title === 'Administration')
            ?.items.find((item) => item.title === 'Themes');
    props.auth.user.permissions = ['themes.manage'];
    expect(themes()).toBeUndefined();

    props.manageThemes = true;
    expect(themes()?.href.url).toBe('/admin/themes');

    props.manageThemes = false;
    expect(themes()).toBeUndefined();
    view.wrapper.unmount();
});

it('updates authorized links and opens only the current group destination', async () => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue(
            new Response(
                JSON.stringify({
                    groups: [
                        {
                            type: 'location',
                            has_more: true,
                            items: [{ key: 'demo', label: 'Demo' }],
                        },
                    ],
                }),
            ),
        ),
    );
    const view = header();
    const updates = () =>
        view.menu.value
            .flatMap((g) => g.items)
            .find((item) => item.title === 'Updates');
    expect(updates()).toBeUndefined();
    props.auth.user.permissions = ['updates.manage'];
    expect(updates()?.href.url).toBe('/admin/updates');
    expect(updates()).not.toHaveProperty('icon');
    await view.wrapper.get('input').setValue('demo');
    await vi.advanceTimersByTimeAsync(250);
    const group = view.groups.value[0];
    view.openGroup(group);
    expect(visit.mock.calls[0][0].url).toBe('/admin/locations');
    expect(view.open.value).toBe(false);
    view.openGroup(group);
    expect(visit).toHaveBeenCalledOnce();
    view.wrapper.unmount();
    expect(unsubscribe).toHaveBeenCalledOnce();
});

it('guards pending changes, allows retries and reflects only confirmed alert changes', () => {
    props.alerts = [
        {
            key: 'failed-tasks',
            level: 'critical',
            count: 2,
            value: null,
            href: null,
            subjects: [],
            dismissed: false,
        },
    ];
    const view = header();
    const alerts = view.alerts;
    const item = props.alerts[0];
    expect(alerts.activeCount.value).toBe(1);
    expect(alerts.critical.value).toBe(true);
    alerts.dismiss(item);
    const options = post.mock.calls[0][2];
    options.onStart();
    alerts.dismiss(item);
    expect(post).toHaveBeenCalledOnce();
    options.onNetworkError();
    options.onFinish();
    expect(alerts.failed.has(item.key)).toBe(true);
    expect(alerts.activeCount.value).toBe(1);
    alerts.dismiss(item);
    const retry = post.mock.calls[1][2];
    retry.onStart();
    expect(alerts.failed.has(item.key)).toBe(false);
    item.dismissed = true;
    retry.onFinish();
    expect(alerts.dismissedCount.value).toBe(1);
    expect(alerts.critical.value).toBe(false);
    alerts.restore(item);
    const undo = restore.mock.calls[0][1];
    undo.onStart();
    undo.onFinish();
    expect(alerts.pending.size).toBe(0);
    view.wrapper.unmount();
});
