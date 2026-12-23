import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import { expect, it, vi } from 'vite-plus/test';
import NavMain from '@/components/NavMain.vue';
import { SidebarProvider } from '@/components/ui/sidebar';

const page = { url: '/admin/backup-targets', props: {} };
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    Link: { props: ['href'], template: '<a :href="href"><slot/></a>' },
}));

const groups = [
    {
        title: 'Administration',
        items: [
            {
                title: 'Backups',
                href: '/admin/panel-backups',
                items: [
                    { title: 'Panel backups', href: '/admin/panel-backups' },
                    { title: 'Backup targets', href: '/admin/backup-targets' },
                ],
            },
        ],
    },
];

it('opens the menu of a sub-page that has an address of its own', () => {
    const view = mount(
        defineComponent(
            () => () => h(SidebarProvider, () => h(NavMain, { groups })),
        ),
        { global: { mocks: { $t: (key: string) => key } } },
    );
    const link = view.get('a[href="/admin/backup-targets"]');

    expect(link.attributes('data-active')).toBe('true');
    expect(
        view.get('[data-test="nav-group-Backups"]').attributes('data-state'),
    ).toBe('open');
});
