import { expect, it, vi } from 'vite-plus/test';
import { useDevices, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

it('starts a new page with the chosen filters and literal name', () => {
    const { form, apply } = useDevices({
        filters: {
            search: null,
            extension: 'ups',
            health: null,
            node: 'n1',
            status: 'denied',
        },
        nodes: [],
        extensions: [],
        devices: {
            data: [],
            links: [],
            total: 0,
            current_page: 2,
            last_page: 2,
        },
    } satisfies Props);
    form.node = '';
    form.search = ' Rack %_ ';
    form.health = 'warning';
    apply();
    const url = new URL(visit.mock.calls[0][0].url, 'https://example.com');
    expect(url.pathname).toBe('/admin/devices');
    expect(Object.fromEntries(url.searchParams)).toEqual({
        search: 'Rack %_',
        extension: 'ups',
        health: 'warning',
        status: 'denied',
    });
});
