import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import AlertBell from '@/components/admin/alerts/AlertBell.vue';
import type { AlertItem } from '@/types/dashboard';

const post = vi.fn();
const destroy = vi.fn();
const pageProps: { alerts?: AlertItem[] } = {};

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    usePage: () => ({ props: pageProps }),
    router: {
        post: (...args: unknown[]) => post(...args),
        delete: (...args: unknown[]) => destroy(...args),
    },
}));

const alert = (overrides: Partial<AlertItem> = {}): AlertItem => ({
    key: 'failed-tasks',
    level: 'critical',
    count: 1,
    value: null,
    href: null,
    subjects: [],
    dismissed: false,
    ...overrides,
});

// The menu's content is rendered in place, as if the bell were opened.
const open = { template: '<div><slot /></div>' };

const mountBell = () =>
    mount(AlertBell, {
        global: {
            stubs: {
                DropdownMenu: open,
                DropdownMenuTrigger: open,
                DropdownMenuContent: open,
            },
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

describe('AlertBell', () => {
    beforeEach(() => {
        post.mockClear();
        destroy.mockClear();
        pageProps.alerts = [];
    });

    it('shows the rejection for the affected alert and clears it only on retry', async () => {
        pageProps.alerts = [alert(), alert({ key: 'drift' })];
        const view = mountBell();
        const button = view.get('[data-test="alert-ignore-failed-tasks"]');
        await button.trigger('click');
        const first = post.mock.calls[0][2];
        first.onStart();
        await button.trigger('click');
        expect(post).toHaveBeenCalledOnce();
        first.onFlash({
            toast: { type: 'error', message: 'İşlem reddedildi.' },
        });
        first.onFinish();
        await view.vm.$nextTick();
        expect(view.get('[role=alert]').text()).toBe('İşlem reddedildi.');
        expect(
            view.get('[data-test="alert-drift"]').find('[role=alert]').exists(),
        ).toBe(false);
        await button.trigger('click');
        const retry = post.mock.calls[1][2];
        retry.onStart();
        await view.vm.$nextTick();
        expect(view.find('[role=alert]').exists()).toBe(false);
        retry.onFinish();
        view.unmount();
    });

    it('shows no count and says all is well without alerts', () => {
        const wrapper = mountBell();

        expect(wrapper.find('[data-test="alert-count"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="alerts-clear"]').exists()).toBe(true);
    });

    it('counts the alerts not ignored, red while one is critical', () => {
        pageProps.alerts = [
            alert(),
            alert({ key: 'memory', level: 'warning' }),
            alert({ key: 'drift', level: 'warning', dismissed: true }),
        ];
        const count = mountBell().find('[data-test="alert-count"]');

        expect(count.text()).toBe('2');
        expect(count.classes()).toContain('bg-destructive');
    });

    it('is amber with warnings only', () => {
        pageProps.alerts = [alert({ key: 'memory', level: 'warning' })];

        expect(
            mountBell().find('[data-test="alert-count"]').classes(),
        ).toContain('bg-status-warning-fill');
    });

    it('names what an alert counts, with translated details', () => {
        pageProps.alerts = [
            alert({
                key: 'nodes-offline',
                count: 7,
                subjects: [
                    {
                        name: 'pve1',
                        detail: 'offline',
                        href: '/admin/clusters/c1',
                    },
                    { name: 'pve2', detail: 'unknown', href: null },
                ],
            }),
        ];
        const item = mountBell().find('[data-test="alert-nodes-offline"]');

        expect(item.text()).toContain('Nodes not online');
        expect(item.text()).toContain('pve1');
        expect(item.text()).toContain('Offline');
        expect(item.text()).toContain('Not reported');
        expect(item.text()).toContain('and 5 more');
        expect(item.find('a[href="/admin/clusters/c1"]').exists()).toBe(true);
    });

    it('ignores an alert and shows an ignored one again', async () => {
        pageProps.alerts = [
            alert(),
            alert({ key: 'drift', level: 'warning', dismissed: true }),
        ];
        const wrapper = mountBell();

        await wrapper
            .find('[data-test="alert-ignore-failed-tasks"]')
            .trigger('click');
        await wrapper
            .find('[data-test="alert-restore-drift"]')
            .trigger('click');

        expect(post).toHaveBeenCalledWith(
            '/admin/dashboard/attention/failed-tasks',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(destroy).toHaveBeenCalledWith(
            '/admin/dashboard/attention/drift',
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
