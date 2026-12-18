import { router } from '@inertiajs/vue3';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { effectScope, type App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Create from '@/pages/admin/servers/bulk/Create.vue';
import Progress from '@/pages/admin/servers/bulk/Show.vue';
import {
    useServerBatchCreate,
    useServerBatchProgress,
    type ServerBatchCreateProps,
    type ServerBatchProgressProps,
} from '@proxmotion/theme-sdk';
import { reactive, nextTick } from 'vue';
const { start, stop } = vi.hoisted(() => ({ start: vi.fn(), stop: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url??href"><slot/></a>',
    },
    usePoll: () => ({ start, stop }),
    setLayoutProps: vi.fn(),
    usePage: () => ({ props: { locale: 'en', errors: {} } }),
}));
const global = { plugins: [(app: App) => installI18n(app, 'en')] };
enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());

const props: ServerBatchCreateProps = {
    requestUuid: 'request-1',
    maxQuantity: 5,
    locations: [{ value: 'a', label: 'East', disabled: false }],
    packages: [],
    templates: [{ value: 't', label: 'Linux' }],
    recent: [],
    initial: { resource_mode: 'custom', location: 'a', os_template: 't' },
};
const capacity = {
    ipv4Free: 1,
    ipv4Placeable: 1,
    ipv4Fits: 1,
    ipv6Free: null,
    ipv6Fits: null,
    placementProblem: null,
};
const progress: ServerBatchProgressProps = {
    batch: { uuid: 'batch', quantity: 2, newBatchUrl: '/new' },
    items: [
        {
            position: 1,
            status: 'succeeded',
            server: { uuid: 's', hostname: 'node-a' },
            error: null,
            canRetry: false,
            configurationChanged: false,
        },
        {
            position: 2,
            status: 'failed',
            server: null,
            error: 'Unavailable',
            canRetry: true,
            configurationChanged: false,
        },
    ],
};
it('renders a custom batch and individual outcomes in the active theme', async () => {
    const page = mount(Create, { props, global });
    expect(page.text()).toContain('Memory (MiB)');
    expect(page.text()).toContain('Review installation');
    const result = mount(Progress, { props: progress, global });
    expect(result.text()).toContain('Unavailable');
    expect(
        result
            .findAll('a')
            .some((a) => a.attributes('href')?.includes('tab=tasks')),
    ).toBe(true);
    expect(
        result.findAll('button').filter((b) => b.text() === 'Retry'),
    ).toHaveLength(1);
});
it('invalidates a late capacity read and submits a reviewed request only once', async () => {
    const scope = effectScope();
    const api = scope.run(() => useServerBatchCreate(props))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const read = vi
        .spyOn(globalThis, 'fetch')
        .mockImplementation(async () => Response.json(capacity));
    expect(api.form).not.toHaveProperty('request_uuid');
    expect(api.form).not.toHaveProperty('post');
    const pending = api.review();
    api.form.quantity = 3;
    await pending;
    expect(api.capacity.value).toBeNull();
    api.submit();
    expect(post).not.toHaveBeenCalled();
    await api.review();
    expect(api.partial.value).toBe(true);
    api.submit();
    api.submit();
    expect(read).toHaveBeenCalledTimes(2);
    expect(post).toHaveBeenCalledOnce();
    expect(post.mock.calls[0][1]).toMatchObject({
        quantity: 3,
        request_uuid: 'request-1',
    });
    scope.stop();
});
it('surfaces validation errors and distinguishes failed capacity reads', async () => {
    const scope = effectScope();
    const api = scope.run(() => useServerBatchCreate(props))!;
    vi.spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(
            Response.json(
                { errors: { quantity: ['Invalid'] } },
                { status: 422 },
            ),
        )
        .mockRejectedValueOnce(new Error());
    await api.review();
    expect(api.form.errors.quantity).toBe('Invalid');
    expect(api.reviewOpen.value).toBe(false);
    await api.review();
    expect(api.previewFailed.value).toBe(true);
    expect(api.capacity.value).toBeNull();
    scope.stop();
});
it('polls only unfinished items and limits retries to eligible failures', async () => {
    const scope = effectScope();
    const data = reactive(structuredClone(progress));
    const api = scope.run(() => useServerBatchProgress(data))!;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    expect(api.active.value).toBe(false);
    api.retryItem(1);
    api.retryItem(3);
    expect(post).not.toHaveBeenCalled();
    data.items[1].configurationChanged = true;
    api.retryItem(2);
    expect(post).not.toHaveBeenCalled();
    data.items[1].configurationChanged = false;
    api.retryItem(2);
    api.retryItem(2);
    expect(post).toHaveBeenCalledOnce();
    data.items[1].status = 'queued';
    await nextTick();
    expect(start).toHaveBeenCalled();
    data.items[1].status = 'succeeded';
    await nextTick();
    expect(stop).toHaveBeenCalled();
    expect(api.ready.value).toBe(2);
    scope.stop();
});
