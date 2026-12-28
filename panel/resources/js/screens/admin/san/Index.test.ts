import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { pathText, useSan, type Props, type SanLunNode } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const node = (active: number | null, wanted: number | null) => ({
    active,
    wanted,
    paths: [],
});
const use = () =>
    useSan({
        luns: {
            data: [
                {
                    wwid: '3600a',
                    alias: null,
                    vendor: 'LIO',
                    model: null,
                    nodes: [node(1, 2), node(2, 2), node(null, 2)],
                },
                { wwid: '3600b', alias: 'fast', nodes: [] },
            ],
        },
        filters: { state: 'all' },
    } as unknown as Props);
const lastUrl = () => visit.mock.calls.at(-1)?.[0].url;

beforeEach(() => vi.clearAllMocks());

it('combines filters and drops empty ones', () => {
    const { form, show } = use();
    form.transport = 'iscsi';
    form.search = ' x ';
    show('unused');
    expect(lastUrl()).toBe('/admin/san?state=unused&transport=iscsi&search=x');
    form.transport = '';
    form.search = ' ';
    show('all');
    expect(lastUrl()).toBe('/admin/san');
});

it('names LUNs and marks only nodes that miss paths', () => {
    const { rows, transportName } = use();
    expect(rows.value.map((row) => row.title)).toEqual(['3600a', 'fast']);
    expect(rows.value[0].hardware).toBe('LIO');
    expect(rows.value[0].nodes.map((row) => row.short)).toEqual([
        true,
        false,
        false,
    ]);
    expect(transportName('fc')).toBe('Fibre Channel');
    expect(transportName('new')).toBe('new');
});

it('describes a path by what is known of it', () => {
    expect(
        pathText({
            address: '192.0.2.2:3260',
            device: '/dev/sdb',
            state: 'active',
            'checker-state': 'ready',
        }),
    ).toBe('192.0.2.2:3260 · /dev/sdb · active/ready');
    expect(pathText({ 'target-wwpn': '0x5001', state: 'running' })).toBe(
        '0x5001 · running',
    );
});

it('forgets only what may be forgotten', () => {
    const { forget } = use();
    const finish = vi.fn();
    forget({ id: 3, forgettable: false } as SanLunNode, finish);
    expect(finish).toHaveBeenCalledOnce();
    expect(visit).not.toHaveBeenCalled();
    forget({ id: 3, forgettable: true } as SanLunNode, finish);
    expect(lastUrl()).toBe('/admin/san/3');
    expect(visit.mock.calls[0][0].method).toBe('delete');
});
