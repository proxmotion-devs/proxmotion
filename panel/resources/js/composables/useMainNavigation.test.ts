import { describe, expect, it, vi } from 'vite-plus/test';
import {
    useMainNavigation,
    useMainNavigationGroups,
} from '@/composables/useMainNavigation';
import { toUrl } from '@/lib/utils';

const permissions = vi.hoisted(() => ({
    manageThemes: true,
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
                'updates.manage',
                'settings.view',
            ] as string[],
        },
    },
}));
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
            '/admin/reports',
            '/admin/errors',
            '/admin/drifts',
            '/admin/system-health',
            '/admin/activity',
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
            '/admin/backup-targets',
            '/admin/users',
            '/admin/updates',
            '/admin/panel-backups',
            '/admin/themes',
            '/admin/settings',
            '/admin/help',
        ]);
    });

    it('groups daily work first, with at most five pages per group', () => {
        const groups = useMainNavigationGroups().value;

        expect(groups.map((group) => group.title)).toEqual([
            'Operate',
            'Monitoring',
            'Infrastructure',
            'Catalog',
            'Administration',
            'Panel',
        ]);
        expect(groups[0].items.map((item) => item.title)).toEqual([
            'Dashboard',
            'Servers',
            'Reports',
        ]);
        expect(
            groups.flatMap((group) => group.items).filter((item) => !item.icon),
        ).toEqual([]);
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
            '/admin/settings/panel_backups',
            '/admin/settings/environment',
        ]);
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
                { title: 'Operate', items: ['Servers'] },
                { title: 'Panel', items: ['Themes', 'Help'] },
            ]);
        } finally {
            permissions.auth.user.permissions = all;
        }
    });
});
