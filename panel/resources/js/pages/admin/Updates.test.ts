import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Updates from '@/pages/admin/Updates.vue';
import type { Props } from '@/screens/admin/Updates';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
}));
const data: Props = {
    current: '1.0.0',
    channel: 'stable',
    configured: false,
    checked: '2026-12-15T00:00:00Z',
    failed: null,
    automatic: true,
    compose: false,
    history: [],
    channels: {
        stable: { entries: [], available: false },
        beta: {
            entries: [
                {
                    version: '1.0.1-beta.2',
                    channel: 'beta',
                    notes: '<b>Text only</b>',
                    url: 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.1-beta.2',
                },
            ],
            available: true,
        },
    },
};
it.each([
    ['en', 'Updates'],
    ['tr', 'Güncellemeler'],
] as const)(
    'previews channels and host commands in %s',
    async (locale, title) => {
        const view = mount(Updates, {
            props: data,
            global: { plugins: [(app: App) => installI18n(app, locale)] },
        });
        expect(view.text()).toContain(title);
        expect(view.get('code').text()).toBe(
            'sudo proxmotion upgrade --stable --check',
        );
        const choose = async (label: string) =>
            view
                .findAll('button')
                .find((b) => b.text() === label)!
                .trigger('click');
        await choose('Beta');
        expect(view.get('summary').text()).toContain('1.0.1-beta.2');
        expect(view.get('details').text()).toContain('<b>Text only</b>');
        expect(view.find('details b').exists()).toBe(false);
        expect(view.findAll('code')[1].text()).toBe(
            'sudo proxmotion upgrade --beta',
        );
        await choose('Docker Compose');
        expect(view.findAll('code')[1].text()).toBe(
            'bash install.sh upgrade --compose --beta',
        );
        await view.setProps({ failed: '2026-12-15T12:00:00Z' });
        expect(view.findAll('code')).toHaveLength(1);
        expect(view.props('channel')).toBe('stable');
        view.unmount();
    },
);
