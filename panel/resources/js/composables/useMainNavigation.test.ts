import { describe, expect, it, vi } from 'vite-plus/test';
import {
    useMainNavigation,
    useMainNavigationGroups,
} from '@/composables/useMainNavigation';
import { toUrl } from '@/lib/utils';

const permissions = vi.hoisted(() => ({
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
    usePage: () => ({ props: permissions }),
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
});
