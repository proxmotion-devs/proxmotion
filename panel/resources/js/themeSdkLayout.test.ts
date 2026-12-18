import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import {
    useLayoutLinks,
    type AppLayoutProps,
    type AuthLayoutProps,
} from '@proxmotion/theme-sdk';
import Settings from '@/layouts/settings/Layout.vue';

const page = reactive({
    url: '/settings/profile?tab=edit',
    props: { auth: { user: null } },
});
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => page,
    Link: { props: ['href'], template: '<a :href="href.url"><slot/></a>' },
}));

it('supports guest and staff destinations without matching sibling route prefixes', () => {
    const links = useLayoutLinks();
    const staff: AppLayoutProps = {
        breadcrumbs: [{ title: 'Dashboard', href: links.dashboard }],
    };
    const guest: AuthLayoutProps = { title: 'Log in' };
    expect(guest.title).toBe('Log in');
    expect(links.home.url).toBe('/');
    expect(staff.breadcrumbs?.[0].href).toEqual({
        url: '/admin',
        method: 'get',
    });
    page.url = '/admin/servers/example?tab=tasks';
    expect(links.isActive('/admin/servers', true)).toBe(true);
    expect(links.isActive('/admin/servers')).toBe(false);
    expect(links.isActive('/admin/server', true)).toBe(false);
});
it('renders settings links through the active layout and follows history', async () => {
    const links = useLayoutLinks();
    page.url = links.settings.value[0].href.url + '?tab=edit';
    const view = mount(Settings, {
        slots: { default: '<p>Child content</p>' },
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(view.find('[data-compass="settings"]').exists()).toBe(
        import.meta.env.PANEL_THEME === 'compass',
    );
    expect(view.text()).toContain('Child content');
    expect(view.findAll('nav a').map((a) => a.text())).toEqual([
        'Profile',
        'Security',
        'Appearance',
        'Notifications',
    ]);
    expect(view.get('[aria-current="page"]').text()).toBe('Profile');
    page.url = links.settings.value[1].href.url + '/passkeys';
    await nextTick();
    expect(view.findAll('[aria-current="page"]')).toHaveLength(1);
    expect(view.get('[aria-current="page"]').text()).toBe('Security');
    view.unmount();
});
