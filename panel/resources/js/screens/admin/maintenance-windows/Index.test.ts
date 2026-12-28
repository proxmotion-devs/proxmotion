import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import type { Props } from './Index';
import Compass from '../../../../../themes/compass/pages/admin/maintenance-windows/Index.vue';
import Default from '../../../../../themes/default/pages/admin/maintenance-windows/Index.vue';

const { visit, permissions } = vi.hoisted(() => ({
    visit: vi.fn(),
    permissions: { list: ['nodes.manage', 'nodes.evacuate'] },
}));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url ?? href"><slot /></a>',
    },
    router: { visit, get: vi.fn(), reload: vi.fn(), on: () => () => {} },
    usePage: () => ({
        props: {
            locale: 'en',
            errors: {},
            auth: { user: { permissions: permissions.list } },
        },
    }),
}));

const base = {
    node: { uuid: 'n1', name: 'pve1', cluster: 'dc1' },
    by: 'Admin',
    reason: 'Kernel update',
    starts_at: '2026-12-28T10:00:00Z',
    ends_at: '2026-12-28T12:00:00Z',
    started_at: null,
    finished_at: null,
    overdue: false,
    evacuate: true,
    auto_finish: false,
    operation: null,
    checks: [],
    note: null,
    servers: 3,
    evacuating: false,
};
const active = {
    ...base,
    uuid: 'w1',
    status: 'active' as const,
    operation: 'op1',
    checks: [
        {
            key: 'sync',
            state: 'ok' as const,
            text: 'ok text',
            params: [] as [],
        },
        {
            key: 'node',
            state: 'failed' as const,
            text: 'failed text',
            params: [] as [],
        },
    ],
};
const props = (open: Props['open']): Props => ({
    open,
    history: {
        data: [{ ...base, uuid: 'w9', status: 'finished' }],
        links: [],
        current_page: 1,
        last_page: 1,
        from: 1,
        to: 1,
        total: 1,
        per_page: 20,
    } as unknown as Props['history'],
    node: null,
    nodes: [{ uuid: 'n1', name: 'pve1', cluster: 'dc1' }],
    maxConcurrency: 10,
});
const render = (component: typeof Default, open: Props['open']) =>
    mount(component, {
        props: props(open),
        attachTo: document.body,
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
            stubs: { GuideBox: true },
        },
    });

beforeEach(() => {
    visit.mockReset();
    permissions.list = ['nodes.manage', 'nodes.evacuate'];
    document.body.innerHTML = '';
});

it.each([
    ['default', Default],
    ['compass', Compass],
])('%s asks before it ends with a failed check', async (theme, page) => {
    const wrapper = render(page as typeof Default, [active]);
    expect(wrapper.text()).toContain('Servers on this node: 3');
    expect(wrapper.text()).toContain('failed text');
    await wrapper.get('[data-test="finish"]').trigger('click');
    expect(visit).not.toHaveBeenCalled();
    await flushPromises();
    document
        .querySelector<HTMLElement>(
            theme === 'default'
                ? '[data-test="confirm-dialog-confirm"]'
                : '[data-test="finish-anyway"]',
        )
        ?.click();
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][1].data).toEqual({ despite_failures: true });
    wrapper.unmount();
});

it.each([
    ['default', Default],
    ['compass', Compass],
])('%s ends, cancels and waits for the moves', async (_, page) => {
    const ready = { ...active, checks: active.checks.slice(0, 1) };
    const wrapper = render(page as typeof Default, [
        ready,
        { ...ready, uuid: 'w2', evacuating: true },
        { ...base, uuid: 'w3', status: 'scheduled' },
    ]);
    const buttons = wrapper.findAll('[data-test="finish"]');
    expect(buttons[1].attributes('disabled')).toBeDefined();
    await buttons[0].trigger('click');
    expect(visit.mock.calls[0][1].data).toEqual({ despite_failures: false });
    await wrapper.get('[data-test="cancel"]').trigger('click');
    expect(visit.mock.calls[1][0].method).toBe('delete');
    wrapper.unmount();
});

it.each([
    ['default', Default],
    ['compass', Compass],
])('%s shows no actions without the permission', (_, page) => {
    permissions.list = ['nodes.view'];
    const wrapper = render(page as typeof Default, [active]);
    for (const name of ['plan', 'finish', 'cancel']) {
        expect(wrapper.find(`[data-test="${name}"]`).exists()).toBe(false);
    }
    wrapper.unmount();
});
