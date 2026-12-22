import { describe, expect, it } from 'vite-plus/test';
import { searchGroups } from '@/lib/globalSearch';
import type { SearchGroup } from '@/lib/globalSearch';

describe('global search destinations', () => {
    it('resolves only known resource and page keys through local routes', () => {
        const groups = searchGroups([
            {
                type: 'page',
                has_more: false,
                items: [
                    'settings.backups',
                    'themes',
                    'create',
                    'constructor',
                    'https://example.org',
                    'settings.unknown',
                ].map((key) => ({ key, label: key })),
            },
            {
                type: 'unknown',
                has_more: false,
                items: [],
            } as unknown as SearchGroup,
            {
                type: 'cluster',
                has_more: true,
                items: [
                    { key: 'demo', label: 'Demo' },
                    { key: '../other', label: 'Other' },
                ],
            },
        ]);
        expect(
            groups.flatMap((g) => g.items.map((item) => item.href.url)),
        ).toEqual([
            '/admin/settings/backups',
            '/settings/appearance',
            '/admin/servers/create',
            '/admin/clusters/demo',
        ]);
        expect(groups[1].more?.url).toBe('/admin/clusters');
        expect(groups[1].items[0].position).toBe(3);
    });
    it.each([
        ['location', 'locations'],
        ['app', 'apps'],
        ['template', 'os-templates'],
        ['package', 'packages'],
        ['user', 'users'],
    ] as const)('links to the matching %s row', (type, path) => {
        const groups = searchGroups([
            {
                type,
                items: [{ key: 'demo-1', label: 'Demo' }],
                has_more: false,
            },
        ]);
        expect(groups[0].items[0].href.url).toBe(
            '/admin/' + path + '?focus=demo-1',
        );
    });
});
