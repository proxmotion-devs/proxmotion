import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import DriftList from '@/components/admin/DriftList.vue';
import type { Drift } from '@/types/admin';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a><slot /></a>' },
    usePage: () => ({ props: { locale: 'en' } }),
    router: {
        post: (...args: unknown[]) => post(...args),
        visit: (...args: unknown[]) => post(...args),
    },
}));

const drift = (overrides: Partial<Drift> = {}): Drift => ({
    uuid: 'd1',
    type: 'unmanaged_vm',
    vmid: 500,
    expected: null,
    actual: { name: 'stray', node: 'pve1', status: 'stopped' },
    first_seen_at: '2026-12-13T10:00:00+00:00',
    last_seen_at: '2026-12-13T10:00:00+00:00',
    cluster: { uuid: 'c1', name: 'dc1' },
    server: null,
    ...overrides,
});

const mountList = (props: Record<string, unknown>) =>
    mount(DriftList, {
        props: { drifts: [drift()], ...props },
        global: {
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

describe('DriftList', () => {
    it('offers the actions of an open drift', () => {
        const text = mountList({}).text();

        expect(text).toContain('Adopt');
        expect(text).toContain('Dismiss');
        expect(text).not.toContain('Show again');
    });

    it('offers only Show again for ignored drifts', () => {
        const wrapper = mountList({
            ignored: true,
            drifts: [drift({ dismissed_at: '2026-12-13T11:00:00+00:00' })],
        });

        expect(wrapper.text()).not.toContain('Adopt');
        expect(wrapper.text()).not.toContain('Dismiss');
        expect(wrapper.text()).toContain('Ignored');
        expect(wrapper.find('[data-test="drift-restore-500"]').exists()).toBe(
            true,
        );
    });
});
