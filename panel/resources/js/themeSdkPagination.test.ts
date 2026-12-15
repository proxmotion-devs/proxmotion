import type { router } from '@inertiajs/vue3';
import { expect, it, vi } from 'vite-plus/test';
import { reactive, nextTick, effectScope } from 'vue';
import {
    useServerList,
    usePagination,
    type ServerListProps,
    type ThemePaginator,
} from '@proxmotion/theme-sdk';

const visit = vi.hoisted(() => vi.fn<typeof router.visit>());
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

it('keeps filtered URLs and makes gaps, null links and the current page inert', () => {
    const url = '/admin/servers?search=web&page=3';
    const source = reactive<ThemePaginator>({
        current_page: 2,
        last_page: 5,
        links: ['&laquo;', '1', '2', '<b>4</b>', '3', '...', '&raquo;'].map(
            (label, i) => ({ label, url: i === 1 ? null : url, active: false }),
        ),
    });
    const p = usePagination(() => source);
    expect(p.visible.value).toBe(true);
    expect(p.previous.value.label).toBe('Previous');
    expect(p.next.value).toEqual({ label: 'Next', url });
    expect(p.pages.value.map((x) => x.url)).toEqual([
        null,
        null,
        null,
        url,
        null,
    ]);
    expect(p.pages.value[1].active).toBe(true);
    expect(p.pages.value[2]).toMatchObject({ kind: 'gap', label: '...' });
    source.links = [];
    source.current_page = 1;
    source.last_page = 1;
    expect(p.previous.value.url).toBeNull();
    expect(p.next.value.url).toBeNull();
    expect(p.visible.value).toBe(false);
});

function setup() {
    visit.mockClear();
    const props = reactive<ServerListProps>({
        search: 'web',
        status: null,
        showTerminated: false,
        servers: {
            data: [],
            total: 120,
            current_page: 3,
            last_page: 3,
            links: [],
        },
    });
    const scope = effectScope();
    const list = scope.run(() => useServerList(props))!;
    return { props, ...list, scope };
}
it('submits explicitly, resets page, prioritizes status and tracks the latest visit', () => {
    const { filters, scope, statusFilter, toggleTerminated } = setup();
    filters.draft.search = '  new host  ';
    expect(visit).not.toHaveBeenCalled();
    statusFilter.value = 'active';
    toggleTerminated(true);
    Object.assign(filters.draft, { status: 'error', showTerminated: true });
    filters.apply();
    expect(filters.pending.value).toBe(true);
    expect(filters.applied.value.search).toBe('web');
    filters.reset();
    const calls = visit.mock.calls;
    const urls = calls.map(([target, options]) => {
        expect(options?.preserveScroll).toBe(true);
        return new URL((target as { url: string }).url, 'https://example.test');
    });
    expect(urls.map((u) => Object.fromEntries(u.searchParams))).toEqual([
        { search: 'web', status: 'active' },
        { search: 'web', terminated: '1' },
        { search: 'new host', status: 'error' },
        {},
    ]);
    calls[2][1]?.onFinish?.(null as never);
    expect(filters.pending.value).toBe(true);
    calls[3][1]?.onFinish?.(null as never);
    expect(filters.pending.value).toBe(false);
    scope.stop();
});
it('retains drafts on partial refresh and follows confirmed history in both directions', async () => {
    const { props, filters, pagination, scope } = setup();
    filters.draft.search = 'typing';
    props.power = {};
    props.servers = { ...props.servers };
    await nextTick();
    expect(filters.draft.search).toBe('typing');
    props.servers.current_page = 2;
    await nextTick();
    expect(filters.draft.search).toBe('web');
    for (const search of ['other', 'web', 'other']) {
        props.search = search;
        props.servers.current_page = search === 'web' ? 3 : 1;
        await nextTick();
        expect(filters.draft.search).toBe(search);
        expect(pagination.current.value).toBe(props.servers.current_page);
    }
    expect(visit).not.toHaveBeenCalled();
    scope.stop();
});
