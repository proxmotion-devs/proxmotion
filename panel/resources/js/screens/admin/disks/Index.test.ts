import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useDisks, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const use = (filters: Partial<Props['filters']> = {}) =>
    useDisks({
        filters: {
            state: 'all',
            cluster: null,
            node: null,
            search: null,
            ...filters,
        },
    } as unknown as Props);
const lastUrl = () => visit.mock.calls.at(-1)?.[0].url;

beforeEach(() => vi.clearAllMocks());

it('sends only the filters that are set', () => {
    const disks = use();
    disks.form.search = ' EX-1 ';
    disks.show('missing');
    expect(lastUrl()).toBe('/admin/node-disks?state=missing&search=EX-1');

    disks.form.search = '';
    disks.show('all');
    expect(lastUrl()).toBe('/admin/node-disks');
});

it('goes from one node to all of them', () => {
    const disks = use({ node: 'n-1', state: 'new' });
    disks.clearNode();
    expect(lastUrl()).toBe('/admin/node-disks?state=new');
});
