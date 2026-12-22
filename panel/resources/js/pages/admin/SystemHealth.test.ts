import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import SystemHealth from '../../../../themes/default/pages/admin/SystemHealth.vue';
import CompassHealth from '../../../../themes/compass/pages/admin/SystemHealth.vue';
const poll = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    usePoll: poll,
}));
it.each([SystemHealth, CompassHealth])(
    'renders dated checks, fixes and unknown agent in each theme',
    (page) => {
        const view = mount(page, {
            props: {
                checks: [
                    {
                        key: 'host_agent',
                        status: 'unknown',
                        message: 'Host agent is not installed.',
                        hint: 'Host service readiness requires the host agent described in ADR 0072.',
                        parameters: {},
                        observed_at: '2026-12-21T12:00:00Z',
                        guide: 'docs/adr/0072-host-agent.md',
                    },
                ],
            },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { GuideBox: { template: '<div><slot /></div>' } },
            },
        });
        expect(view.text()).toContain('Host agent is not installed.');
        expect(view.text()).toContain('Unknown');
        expect(view.text()).toContain('How to fix');
        expect(view.text()).toContain('Observed at');
        expect(view.find('a').attributes('href')).toContain(
            '0072-host-agent.md',
        );
        expect(poll).toHaveBeenCalledWith(30000, { only: ['checks'] });
    },
);
