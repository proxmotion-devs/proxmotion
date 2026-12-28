import { beforeEach, expect, it, vi } from 'vite-plus/test';
import {
    useNodePools,
    usePoolCommand,
    type ListedPool,
    type Props,
} from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const use = (filters: Partial<Props['filters']> = {}) =>
    useNodePools({
        pools: {
            data: [
                { size_bytes: 100, used_bytes: null, details: {} },
                { size_bytes: 100, used_bytes: 0, details: {} },
            ],
        },
        filters: { state: 'all', ...filters },
    } as unknown as Props);
const lastUrl = () => visit.mock.calls.at(-1)?.[0].url;

beforeEach(() => vi.clearAllMocks());

it('sends only the filters that are set', () => {
    const pools = use({ node: 'n1', kind: 'lvm' });
    pools.form.search = ' data ';
    pools.show('unused');
    expect(lastUrl()).toBe(
        '/admin/node-pools?state=unused&kind=lvm&node=n1&search=data',
    );
    pools.clearNode();
    expect(lastUrl()).toBe(
        '/admin/node-pools?state=unused&kind=lvm&search=data',
    );
    pools.form.kind = '';
    pools.form.search = '';
    pools.show('all');
    expect(lastUrl()).toBe('/admin/node-pools');
});

it('keeps unknown usage separate from zero', () => {
    expect(use().rows.value.map((row) => row.percent)).toEqual([null, 0]);
});

it('forgets missing pools only', () => {
    const { forget } = use();
    const finish = vi.fn();
    forget({ id: 3, is_present: true } as ListedPool, finish);
    expect(finish).toHaveBeenCalledOnce();
    expect(visit).not.toHaveBeenCalled();
    forget({ id: 3, is_present: false } as ListedPool, finish);
    expect(lastUrl()).toBe('/admin/node-pools/3');
    expect(visit.mock.calls[0][0].method).toBe('delete');
});

it('builds locally for a disk of the selected node only', () => {
    const node = { name: 'pve1', uuid: 'n1', cluster: 'dc' };
    const disk = {
        id: 1,
        devpath: '/dev/sdb',
        serial: 'EX-1',
        model: null,
        size_bytes: null,
    };
    const { choice, command } = usePoolCommand({
        nodes: [
            { ...node, disks: [disk] },
            { ...node, uuid: 'n2', name: 'pve2', disks: [] },
        ],
        node,
    });
    choice.name = 'data';
    expect(command.value).toBeNull();
    choice.disk = 1;
    expect(command.value).toContain('/nodes/pve1/disks/directory');
    choice.node = 'n2';
    expect(command.value).toBeNull();
    expect(visit).not.toHaveBeenCalled();
});
