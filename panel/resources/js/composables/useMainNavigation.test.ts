import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import NavMain from '@/components/NavMain.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import {
    useMainNavigation,
    useMainNavigationGroups,
} from '@/composables/useMainNavigation';
import { toUrl } from '@/lib/utils';
import type { SharedModule } from '@/types/navigation';

const permissions = vi.hoisted(() => ({
    modules: [] as SharedModule[],
    auth: {
        user: {
            permissions: [
                'dashboard.view',
                'servers.view',
                'drift.view',
                'errors.view',
                'audit.view',
                'system_health.view',
                'panel_backups.view',
                'reports.view',
                'locations.view',
                'clusters.view',
                'ip_pools.view',
                'placement_groups.view',
                'dns_providers.view',
                'os_templates.view',
                'packages.view',
                'firewall_rulesets.view',
                'apps.view',
                'billing.view',
                'backup_targets.view',
                'users.view',
                'nodes.view',
                'updates.manage',
                'settings.view',
            ] as string[],
        },
    },
}));
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ url: '/admin', props: permissions }),
    Link: {
        props: ['href'],
        template: '<a :href="href.url ?? href"><slot /></a>',
    },
}));

describe('useMainNavigation', () => {
    it('links to the admin pages', () => {
        const items = useMainNavigation().value;

        expect(items.map((item) => toUrl(item.href))).toEqual([
            '/admin',
            '/admin/servers',
            '/admin/server-backups',
            '/admin/backup-jobs',
            '/admin/tasks',
            '/admin/reports',
            '/admin/clusters',
            '/admin/node-updates',
            '/admin/storage',
            '/admin/locations',
            '/admin/placement-groups',
            '/admin/ip-pools',
            '/admin/dns-providers',
            '/admin/packages',
            '/admin/os-templates',
            '/admin/apps',
            '/admin/firewall-rulesets',
            '/admin/notifications',
            '/admin/errors',
            '/admin/system-health',
            '/admin/drifts',
            '/admin/activity',
            '/admin/billing-systems',
            '/admin/users',
            '/admin/settings',
            '/admin/panel-backups',
            '/admin/updates',
            '/admin/help',
        ]);
    });

    it('groups daily work first, with at most seven pages per group', () => {
        const groups = useMainNavigationGroups().value;

        expect(groups.map((group) => group.title)).toEqual([
            'Operate',
            'Infrastructure',
            'Catalog',
            'Monitoring',
            'Administration',
        ]);
        expect(groups[0].items.map((item) => item.title)).toEqual([
            'Dashboard',
            'Servers',
            'Server backups',
            'Backup jobs',
            'Tasks',
            'Reports',
        ]);
        expect(
            groups.flatMap((group) => group.items).filter((item) => !item.icon),
        ).toEqual([]);
        expect(
            Math.max(...groups.map((group) => group.items.length)),
        ).toBeLessThanOrEqual(7);
    });

    it('puts Devices next to Extensions for extension viewers', () => {
        const all = permissions.auth.user.permissions;
        permissions.auth.user.permissions = ['extensions.view'];
        try {
            const items = useMainNavigation().value;
            const index = items.findIndex(
                (item) => item.title === 'Extensions',
            );
            expect(index).toBeGreaterThanOrEqual(0);
            expect(toUrl(items[index + 1].href)).toBe('/admin/devices');
            expect(items[index + 1].icon).toBeDefined();
        } finally {
            permissions.auth.user.permissions = all;
        }
    });

    it('lists the reports under Reports', () => {
        const reports = useMainNavigation().value.find(
            (item) => item.title === 'Reports',
        );

        expect(reports?.items?.map((item) => toUrl(item.href))).toEqual([
            '/admin/reports/capacity',
            '/admin/reports/sellable',
            '/admin/reports/forecast',
            '/admin/reports/traffic',
            '/admin/reports/servers',
            '/admin/reports/operations',
            '/admin/reports/devices',
        ]);
    });

    it('lists the pages of Panel settings under it', () => {
        const settings = useMainNavigation().value.find(
            (item) => item.title === 'Panel settings',
        );

        expect(settings?.items?.map((item) => toUrl(item.href))).toEqual([
            '/admin/settings/general',
            '/admin/settings/branding',
            '/admin/settings/security',
            '/admin/settings/servers',
            '/admin/settings/usage',
            '/admin/settings/backups',
            '/admin/settings/monitoring',
            '/admin/settings/notifications',
        ]);
    });
    it('opens the first page of a menu the administrator may see', () => {
        const all = permissions.auth.user.permissions;
        permissions.auth.user.permissions = ['backup_targets.view'];
        try {
            const backups = useMainNavigation().value.find(
                (item) => item.title === 'Backups',
            );

            expect(toUrl(backups?.href ?? '')).toBe('/admin/backup-targets');
            expect(backups?.items).toHaveLength(1);
        } finally {
            permissions.auth.user.permissions = all;
        }
    });
    it('hides pages the administrator has no permission for', () => {
        const all = permissions.auth.user.permissions;
        permissions.auth.user.permissions = ['servers.view'];
        try {
            expect(
                useMainNavigationGroups().value.map((group) => ({
                    title: group.title,
                    items: group.items.map((item) => item.title),
                })),
            ).toEqual([
                {
                    title: 'Operate',
                    items: ['Servers', 'Server backups', 'Tasks'],
                },
                { title: 'Monitoring', items: ['Notifications'] },
                { title: 'Administration', items: ['Help'] },
            ]);
        } finally {
            permissions.auth.user.permissions = all;
        }
    });

    it('adds a Modules group after Administration when shared modules exist and renders third-party names as literal text', () => {
        permissions.modules = [
            {
                key: 'single',
                name: 'Rack Inventory',
                pages: [{ title: 'Overview', href: '/admin/modules/single' }],
            },
            {
                key: 'multi',
                name: 'Custom Billing',
                pages: [
                    { title: 'Summary', href: '/admin/modules/multi' },
                    {
                        title: 'Invoices',
                        href: '/admin/modules/multi/invoices',
                    },
                ],
            },
        ];
        try {
            const groups = useMainNavigationGroups().value;
            const modulesGroup = groups.at(-1);
            expect(modulesGroup?.title).toBe('Modules');
            expect(modulesGroup?.items).toHaveLength(2);

            const [single, multi] = modulesGroup!.items;
            expect(single.title).toBe('Rack Inventory');
            expect(single.literal).toBe(true);
            expect(single.icon).toBeDefined();
            expect(toUrl(single.href)).toBe('/admin/modules/single');
            expect(single.items).toBeUndefined();

            expect(multi.title).toBe('Custom Billing');
            expect(multi.literal).toBe(true);
            expect(multi.icon).toBeDefined();
            expect(toUrl(multi.href)).toBe('/admin/modules/multi');
            expect(
                multi.items?.map((item) => ({
                    title: item.title,
                    url: toUrl(item.href),
                    literal: item.literal,
                })),
            ).toEqual([
                {
                    title: 'Summary',
                    url: '/admin/modules/multi',
                    literal: true,
                },
                {
                    title: 'Invoices',
                    url: '/admin/modules/multi/invoices',
                    literal: true,
                },
            ]);

            const knownKeys: Record<string, string> = {
                Modules: 'Modüller',
                Extensions: 'Eklentiler',
            };
            const strictTranslate = (key: string) => {
                if (!Object.hasOwn(knownKeys, key)) {
                    throw new Error(`Unexpected translation lookup: ${key}`);
                }
                return knownKeys[key];
            };

            const wrapper = mount(
                {
                    components: { SidebarProvider, NavMain, Breadcrumbs },
                    setup() {
                        return {
                            groups: [modulesGroup!],
                            breadcrumbs: [
                                {
                                    title: 'Extensions',
                                    href: '/admin/extensions',
                                },
                                {
                                    title: 'Custom Billing',
                                    href: '/admin/modules/multi',
                                    literal: true,
                                },
                                {
                                    title: 'Invoices',
                                    href: '/admin/modules/multi/invoices',
                                    literal: true,
                                },
                            ],
                        };
                    },
                    template:
                        '<SidebarProvider default-open><NavMain :groups="groups" /><Breadcrumbs :breadcrumbs="breadcrumbs" /></SidebarProvider>',
                },
                {
                    global: {
                        mocks: { $t: strictTranslate },
                    },
                },
            );

            expect(wrapper.text()).toContain('Modüller');
            expect(wrapper.text()).toContain('Rack Inventory');
            expect(wrapper.text()).toContain('Custom Billing');
            expect(wrapper.text()).toContain('Invoices');
            expect(wrapper.text()).toContain('Eklentiler');
            wrapper.unmount();
        } finally {
            permissions.modules = [];
        }
    });
});
