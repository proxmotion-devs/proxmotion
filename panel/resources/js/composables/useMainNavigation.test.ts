import { describe, expect, it, vi } from 'vite-plus/test';
import {
    useMainNavigation,
    useMainNavigationGroups,
} from '@/composables/useMainNavigation';
import { toUrl } from '@/lib/utils';

const permissions = vi.hoisted(() => ({ manageThemes: true }));
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: permissions }),
}));

describe('useMainNavigation', () => {
    it('hides Themes when the administrator cannot manage them', () => {
        permissions.manageThemes = false;
        try {
            expect(
                useMainNavigation().value.map((item) => item.title),
            ).not.toContain('Themes');
        } finally {
            permissions.manageThemes = true;
        }
    });
    it('links to the admin pages', () => {
        const items = useMainNavigation().value;

        expect(items.map((item) => toUrl(item.href))).toEqual([
            '/admin',
            '/admin/servers',
            '/admin/drifts',
            '/admin/reports',
            '/admin/locations',
            '/admin/clusters',
            '/admin/ip-pools',
            '/admin/placement-groups',
            '/admin/dns-providers',
            '/admin/os-templates',
            '/admin/packages',
            '/admin/firewall-rulesets',
            '/admin/apps',
            '/admin/billing-systems',
            '/admin/users',
            '/admin/themes',
            '/admin/updates',
            '/admin/settings',
            '/admin/help',
        ]);
    });

    it('groups daily work first, with at most five pages per group', () => {
        const groups = useMainNavigationGroups().value;

        expect(groups.map((group) => group.title)).toEqual([
            'Operate',
            'Infrastructure',
            'Catalog',
            'Administration',
            'Panel',
        ]);
        expect(groups[0].items.map((item) => item.title)).toEqual([
            'Dashboard',
            'Servers',
            'Drift report',
            'Reports',
        ]);
        expect(
            Math.max(...groups.map((group) => group.items.length)),
        ).toBeLessThanOrEqual(5);
    });

    it('lists the reports under Reports', () => {
        const reports = useMainNavigation().value.find(
            (item) => item.title === 'Reports',
        );

        expect(reports?.items?.map((item) => toUrl(item.href))).toEqual([
            '/admin/reports/capacity',
            '/admin/reports/traffic',
            '/admin/reports/servers',
            '/admin/reports/operations',
        ]);
    });

    it('lists the pages of Panel settings under it', () => {
        const settings = useMainNavigation().value.find(
            (item) => item.title === 'Panel settings',
        );

        expect(settings?.items?.map((item) => toUrl(item.href))).toEqual([
            '/admin/settings/servers',
            '/admin/settings/backups',
            '/admin/settings/network',
            '/admin/settings/usage',
            '/admin/settings/general',
            '/admin/settings/monitoring',
            '/admin/settings/notifications',
            '/admin/settings/branding',
            '/admin/settings/environment',
        ]);
    });
});
