import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import AlertBanner from '@/components/admin/alerts/AlertBanner.vue';
import type { AlertItem } from '@/types/dashboard';

const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    router: {
        post: (...args: unknown[]) => post(...args),
    },
}));

const alert = (overrides: Partial<AlertItem> = {}): AlertItem => ({
    key: 'failed-tasks',
    level: 'critical',
    count: 2,
    value: null,
    href: null,
    subjects: [],
    dismissed: false,
    ...overrides,
});

const mountBanner = (alerts: AlertItem[]) =>
    mount(AlertBanner, {
        props: { alerts },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('AlertBanner', () => {
    beforeEach(() => post.mockReset());

    it('ignores one alert as the bell does', async () => {
        const wrapper = mountBanner([alert()]);

        await wrapper
            .get('[data-test="banner-ignore-failed-tasks"]')
            .trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toContain('failed-tasks');
    });

    it('ignores every alert one after the other', async () => {
        post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options?: { onSuccess: () => void },
            ) => options?.onSuccess(),
        );
        const wrapper = mountBanner([
            alert(),
            alert({ key: 'offline-nodes', level: 'warning' }),
        ]);

        await wrapper.get('[data-test="banner-ignore-all"]').trigger('click');

        expect(
            post.mock.calls
                .map((call) => call[0])
                .filter((url) => typeof url === 'string'),
        ).toEqual([
            expect.stringContaining('failed-tasks'),
            expect.stringContaining('offline-nodes'),
        ]);
    });

    it('shows nothing without alerts', () => {
        expect(mountBanner([]).find('[role="alert"]').exists()).toBe(false);
    });
});
