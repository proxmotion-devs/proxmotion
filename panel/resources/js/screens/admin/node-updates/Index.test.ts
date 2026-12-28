import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import type { Props } from './Index';
import Compass from '../../../../../themes/compass/pages/admin/node-updates/Index.vue';
import Default from '../../../../../themes/default/pages/admin/node-updates/Index.vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    Link: {
        props: ['href'],
        template: '<a :href="href.url ?? href"><slot /></a>',
    },
    router: { visit, get: vi.fn() },
    usePage: () => ({
        props: {
            locale: 'en',
            auth: { user: { permissions: ['clusters.sync'] } },
        },
    }),
}));

const node = {
    uuid: 'n1',
    name: 'pve1',
    cluster: 'dc1',
    status: 'online' as const,
    manager: '9.3.1',
    debian: 'trixie',
    kernel: '7.0.14-34-pve',
    newer_kernel: '7.0.14-36-pve',
    error: null,
    pending: 2,
    pending_by_origin: { Proxmox: 1, Debian: 1 },
    has_problems: true,
    refreshed_at: '2026-12-28T00:00:00Z',
    refresh_failed: true,
    read_at: '2026-12-28T00:10:00Z',
};
const props: Props = {
    clusters: [
        {
            uuid: 'c1',
            name: 'dc1',
            nodes: [node, { ...node, uuid: 'n2', name: 'pve2', pending: null }],
            differences: [
                {
                    name: 'qemu-server',
                    versions: [
                        { version: '9.2.26', nodes: ['pve2'] },
                        { version: '9.2.24', nodes: ['pve1'] },
                    ],
                },
            ],
        },
    ],
    options: [{ uuid: 'c1', name: 'dc1' }],
    cluster: 'c1',
    node: {
        ...node,
        updates: [
            {
                name: 'sudo',
                title: 'Super user',
                from: '1',
                to: '2',
                origin: 'Debian',
            },
        ],
        repositories: [
            {
                name: 'proxmox.sources',
                origin: 'Proxmox',
                uris: ['http://download.example.com'],
                suites: ['trixie'],
                components: ['pve-no-subscription'],
                is_enabled: true,
            },
        ],
        problems: ['old suite configured'],
    },
};
const global = {
    mocks: {
        $t: (key: string, values: Record<string, string> = {}) =>
            Object.entries(values).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
    },
};

beforeEach(() => visit.mockClear());

it.each([
    ['default', Default],
    ['compass', Compass],
])('shows the updates and what differs in %s', async (_, page) => {
    const wrapper = mount(page, { props, global });
    const text = wrapper.text();

    for (const part of [
        'pve1',
        'Proxmox: 1, Debian: 1',
        '7.0.14-36-pve',
        'qemu-server',
        '9.2.24',
        'sudo',
        'proxmox.sources',
        'old suite configured',
        'Not read yet',
    ]) {
        expect(text).toContain(part);
    }

    await wrapper.get('[data-test="read-again"]').trigger('click');
    expect(visit).toHaveBeenCalledWith(
        expect.objectContaining({ url: '/admin/node-updates/read' }),
        expect.objectContaining({ data: { cluster: 'c1' } }),
    );
});
