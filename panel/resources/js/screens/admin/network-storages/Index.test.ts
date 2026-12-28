import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { useNetworkStorages, type NetworkStorage, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const use = () =>
    useNetworkStorages({
        storages: {
            data: [
                {
                    total_bytes: 100,
                    used_bytes: null,
                    nodes: [{ state: 'offline' }, { state: 'unreachable' }],
                },
                { total_bytes: 100, used_bytes: 0, nodes: [] },
            ],
        },
        filters: { state: 'all' },
    } as unknown as Props);
const lastUrl = () => visit.mock.calls.at(-1)?.[0].url;

beforeEach(() => vi.clearAllMocks());

it('combines filters and drops empty ones', () => {
    const { form, show } = use();
    form.search = ' x ';
    form.type = 'cifs';
    form.cluster = 'dc';
    show('disabled');
    expect(lastUrl()).toBe(
        '/admin/network-storages?state=disabled&type=cifs&cluster=dc&search=x',
    );
    form.type = '';
    form.cluster = '';
    form.search = ' ';
    show('all');
    expect(lastUrl()).toBe('/admin/network-storages');
});

it('distinguishes an offline node, a lost share and unknown usage', () => {
    const { rows } = use();
    expect(rows.value.map((row) => row.percent)).toEqual([null, 0]);
    expect(rows.value[0].nodes.map((node) => node.label)).toEqual([
        'Node offline',
        'Not reachable since :time',
    ]);
});

it('forgets only missing records', () => {
    const { forget } = use();
    const finish = vi.fn();
    forget({ id: 3, is_present: true } as NetworkStorage, finish);
    expect(finish).toHaveBeenCalledOnce();
    expect(visit).not.toHaveBeenCalled();
    forget({ id: 3, is_present: false } as NetworkStorage, finish);
    expect(lastUrl()).toBe('/admin/network-storages/3');
    expect(visit.mock.calls[0][0].method).toBe('delete');
});
