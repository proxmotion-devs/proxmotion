import { expect, it, vi } from 'vite-plus/test';
import { pgTone, useCeph, type Props } from './Index';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit } }));

const osd = (id: number, changes = {}) => ({
    id,
    host: 'pve1',
    node: 'uuid',
    class: 'ssd',
    up: true,
    in: true,
    used_bytes: 50,
    total_bytes: 100,
    pgs: 3,
    latency_ms: 0,
    version: '20.2.5',
    ...changes,
});
const daemon = (kind: string, state: string, quorum: boolean | null) => ({
    kind,
    name: 'a',
    host: 'a',
    node: null,
    state,
    quorum,
    version: null,
});
const props = {
    clusters: [],
    ceph: {
        figures: {
            pg_states: [
                { name: 'active+undersized+degraded', count: 3 },
                { name: 'active+clean', count: 30 },
            ],
            bytes_total: 200,
            bytes_used: 50,
            degraded_objects: 4,
            misplaced_objects: 0,
            unfound_objects: 0,
            recovering_bytes_per_sec: 0,
        },
        osds: [osd(0), osd(1, { in: false }), osd(2, { up: false })],
        daemons: [
            daemon('mon', 'running', true),
            daemon('mon', 'running', false),
            daemon('mgr', 'stopped', null),
            daemon('mds', 'up:active', null),
        ],
    },
} as unknown as Props;

it('judges placement group states by what they mean for the data', () => {
    expect(
        [
            'active+clean',
            'active+clean+scrubbing+deep',
            'active+undersized+degraded',
            'active+remapped+backfilling',
            'peering',
            'active+clean+inconsistent',
            'unknown',
        ].map(pgTone),
    ).toEqual([
        'success',
        'success',
        'warning',
        'warning',
        'danger',
        'danger',
        'danger',
    ]);
});

it('puts broken OSDs first and names what runs', () => {
    const ceph = useCeph(props);
    expect(ceph.osds.value.map(({ id, state }) => [id, state])).toEqual([
        [1, 'Out of use'],
        [2, 'Stopped'],
        [0, 'Running'],
    ]);
    expect(ceph.daemons.value.map(({ stateLabel }) => stateLabel)).toEqual([
        'Running',
        'Not in the quorum',
        'Stopped',
        'up:active',
    ]);
    expect(ceph.pgStates.value[0].name).toBe('active+clean');
    expect(ceph.usedRatio.value).toBe(0.25);
    expect(ceph.recovering.value).toBe(true);
    expect([0.5, 0.86, 0.95].map(ceph.usageTone)).toEqual([
        'success',
        'warning',
        'danger',
    ]);
});

it('has nothing to show without Ceph and opens another cluster', () => {
    const ceph = useCeph({ clusters: [], ceph: null });
    expect(ceph.osds.value).toEqual([]);
    expect(ceph.usedRatio.value).toBeNull();
    expect(ceph.recovering.value).toBe(false);
    expect(ceph.healthLabel(null)).toBe('Unknown');
    ceph.choose('b');
    expect(visit).toHaveBeenCalledOnce();
});
