import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import type { App } from 'vue';
import { installI18n } from '@/lib/i18n';
import Updates from '@/pages/admin/Updates.vue';
import CompassUpdates from '../../../../themes/compass/pages/admin/Updates.vue';
import type { Props } from '@/screens/admin/Updates';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    usePage: () => ({ props: { locale: 'en', timezone: 'UTC' } }),
    // These mounts supply resolved props without an Inertia page context.
    Deferred: { template: '<slot />' },
    router: { reload: (...args: unknown[]) => reload(...args) },
}));
const reload = vi.fn();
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
                    notes_html: '<p>Text only</p>',
                    url: 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.1-beta.2',
                },
            ],
            available: true,
            newer: ['1.0.1-beta.2'],
        },
    },
    preflight: [
        {
            key: 'disk',
            label: 'Disk space',
            status: 'failed',
            message:
                'Only :free GiB free under storage/; at least :needed GiB is needed.',
            replace: { free: '0.5', needed: '1.0' },
        },
    ],
    upgrades: [
        {
            id: 1,
            from: '0.9.0',
            to: '1.0.0',
            status: 'succeeded',
            migrations: 3,
            backup: 'b1',
            error: null,
            started_at: '2026-12-14T00:00:00Z',
            finished_at: '2026-12-14T00:01:00Z',
        },
    ],
    can: { backup: true },
};
it.each([Updates, CompassUpdates])(
    'shows an up-to-date target without a failure summary in each theme',
    (page) => {
        const view = mount(page, {
            props: {
                ...data,
                current: '1.0.7',
                target: null,
                channels: {
                    stable: {
                        entries: [
                            {
                                version: '1.0.7',
                                channel: 'stable',
                                url: 'https://github.com/proxmotion-devs/proxmotion/releases/tag/v1.0.7',
                                notes: '# Proxmotion 1.0.7',
                                notes_html:
                                    '<h1>Proxmotion 1.0.7</h1><ul><li>Fixed updates</li></ul>',
                            },
                        ],
                        available: false,
                        newer: [],
                    },
                },
                preflight: [
                    {
                        key: 'target',
                        label: 'Target version',
                        status: 'ok',
                        message:
                            'Up to date: no newer version on this channel.',
                        replace: {},
                    },
                ],
            },
            global: { plugins: [(app: App) => installI18n(app, 'en')] },
        });
        expect(view.get('[data-test="preflight-target"]').text()).toContain(
            'OK',
        );
        expect(view.text()).toContain(
            'Up to date: no newer version on this channel.',
        );
        expect(view.text()).not.toContain('Checks failed:');
        expect(view.findAll('[role="alert"]')).toHaveLength(0);
        expect(view.get('h3').text()).toBe('Proxmotion 1.0.7');
        expect(view.text()).toContain('Fixed updates');
        view.unmount();
    },
);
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
        expect(view.get('details').text()).toContain('Text only');
        expect(view.find('details b').exists()).toBe(false);
        expect(reload).toHaveBeenCalledWith({
            only: ['preflight', 'target', 'agentPlan'],
            data: { channel: 'beta', target: '1.0.1-beta.2' },
        });
        expect(view.findAll('code')[1].text()).toBe(
            'sudo proxmotion upgrade --version 1.0.1-beta.2',
        );
        expect(view.get('[data-test="update-history"]').text()).toContain(
            '0.9.0 → 1.0.0',
        );
        expect(view.get('[role="alert"]').text()).toContain(
            locale === 'en' ? 'Disk space' : 'Disk',
        );
        await choose('Docker Compose');
        expect(view.findAll('code')[1].text()).toBe(
            'bash install.sh upgrade --compose --version 1.0.1-beta.2',
        );
        await view.setProps({ failed: '2026-12-15T12:00:00Z' });
        expect(view.findAll('code')).toHaveLength(1);
        expect(view.props('channel')).toBe('stable');
        view.unmount();
    },
);
