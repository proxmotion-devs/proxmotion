import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { index } from '@/routes/admin/ceph';

export type CephOsd = {
    id: number;
    host: string | null;
    node: string | null;
    class: string | null;
    up: boolean;
    in: boolean;
    used_bytes: number | null;
    total_bytes: number | null;
    pgs: number | null;
    latency_ms: number | null;
    version: string | null;
};

export type CephPool = {
    name: string;
    type: string | null;
    size: number | null;
    min_size: number | null;
    pgs: number | null;
    pgs_final: number | null;
    autoscale: string | null;
    rule: string | null;
    used_bytes: number | null;
    used_ratio: number | null;
    applications: string[];
    storages: string[];
};

export type CephDaemon = {
    kind: 'mon' | 'mgr' | 'mds';
    name: string;
    host: string | null;
    node: string | null;
    state: string;
    quorum: boolean | null;
    version: string | null;
};

export type CephFigures = {
    osds: number | null;
    osds_up: number | null;
    osds_in: number | null;
    pgs: number | null;
    pg_states: { name: string; count: number }[];
    bytes_total: number | null;
    bytes_used: number | null;
    bytes_avail: number | null;
    num_objects: number | null;
    degraded_objects: number;
    degraded_ratio: number;
    misplaced_objects: number;
    misplaced_ratio: number;
    unfound_objects: number;
    recovering_bytes_per_sec: number;
    read_bytes_sec: number;
    write_bytes_sec: number;
    read_op_per_sec: number;
    write_op_per_sec: number;
};

export type CephDetails = {
    uuid: string;
    name: string;
    health: string | null;
    checks: { severity: string; message: string }[];
    fsid: string | null;
    has_manager: boolean;
    /** False when the administrator reaches only some of the nodes. */
    complete: boolean;
    figures: CephFigures;
    flags: string[];
    daemons: CephDaemon[];
    file_systems: {
        name: string;
        metadata_pool: string | null;
        data_pool: string | null;
        storages: string[];
    }[];
    osds: CephOsd[];
    pools: CephPool[];
    versions: string[];
    read_at: string | null;
    usage_read_at: string | null;
    stale: boolean;
    usage_stale: boolean;
};

export type Props = {
    clusters: { uuid: string; name: string; health: string | null }[];
    ceph: CephDetails | null;
};

type Tone = 'success' | 'warning' | 'danger';

const healthLabels: Record<string, string> = {
    HEALTH_OK: 'Healthy',
    HEALTH_WARN: 'Warning',
    HEALTH_ERR: 'Error',
};
const daemonKinds: Record<CephDaemon['kind'], string> = {
    mon: 'Monitor',
    mgr: 'Manager',
    mds: 'Metadata server',
};
const daemonStates: Record<string, string> = {
    running: 'Running',
    active: 'Active',
    standby: 'Standby',
    stopped: 'Stopped',
    unknown: 'Unknown',
};

const broken = new Set([
    'down',
    'incomplete',
    'inconsistent',
    'stale',
    'unknown',
    'backfill_toofull',
    'recovery_toofull',
    'snaptrim_error',
    'failed_repair',
]);
const harmless = new Set([
    'active',
    'clean',
    'scrubbing',
    'deep',
    'snaptrim',
    'snaptrim_wait',
]);

/** What a placement group state means for its data. */
export function pgTone(state: string): Tone {
    const parts = state.split('+');
    if (!parts.includes('active') || parts.some((part) => broken.has(part)))
        return 'danger';
    return parts.includes('clean') && parts.every((part) => harmless.has(part))
        ? 'success'
        : 'warning';
}

const cephTone = (health: string | null): Tone =>
    health === 'HEALTH_OK'
        ? 'success'
        : health === 'HEALTH_ERR'
          ? 'danger'
          : 'warning';

/** From 85 per cent Ceph calls an OSD nearly full, from 90 it stops backfilling to it. */
const usageTone = (ratio: number | null): Tone =>
    ratio === null || ratio < 0.85
        ? 'success'
        : ratio < 0.9
          ? 'warning'
          : 'danger';

export function useCeph(props: Readonly<Props>) {
    const figures = computed(() => props.ceph?.figures ?? null);
    return {
        healthLabel: (health: string | null) =>
            (health !== null && healthLabels[health]) || 'Unknown',
        cephTone,
        usageTone,
        pgStates: computed(() =>
            [...(figures.value?.pg_states ?? [])]
                .map((state) => ({ ...state, tone: pgTone(state.name) }))
                .sort((a, b) => b.count - a.count),
        ),
        usedRatio: computed(() => {
            const { bytes_used, bytes_total } = figures.value ?? {};
            return bytes_total && bytes_used !== null
                ? (bytes_used ?? 0) / bytes_total
                : null;
        }),
        recovering: computed(
            () =>
                figures.value !== null &&
                (figures.value.degraded_objects > 0 ||
                    figures.value.misplaced_objects > 0 ||
                    figures.value.unfound_objects > 0 ||
                    figures.value.recovering_bytes_per_sec > 0),
        ),
        // OSDs that are down or out come first.
        osds: computed(() =>
            (props.ceph?.osds ?? [])
                .map((osd) => ({
                    ...osd,
                    ratio:
                        osd.total_bytes && osd.used_bytes !== null
                            ? osd.used_bytes / osd.total_bytes
                            : null,
                    state: !osd.up
                        ? 'Stopped'
                        : !osd.in
                          ? 'Out of use'
                          : 'Running',
                    tone: (!osd.up
                        ? 'danger'
                        : !osd.in
                          ? 'warning'
                          : 'success') as Tone,
                }))
                .sort(
                    (a, b) =>
                        Number(a.up && a.in) - Number(b.up && b.in) ||
                        a.id - b.id,
                ),
        ),
        daemons: computed(() =>
            (props.ceph?.daemons ?? []).map((daemon) => {
                const running =
                    daemon.kind === 'mon'
                        ? daemon.quorum === true
                        : !['stopped', 'unknown'].includes(daemon.state);
                return {
                    ...daemon,
                    kindLabel: daemonKinds[daemon.kind],
                    stateLabel:
                        daemon.kind === 'mon' &&
                        daemon.state === 'running' &&
                        !running
                            ? 'Not in the quorum'
                            : (daemonStates[daemon.state] ?? daemon.state),
                    tone: (running ? 'success' : 'warning') as Tone,
                };
            }),
        ),
        choose: (cluster: string) =>
            router.visit(index({ query: { cluster } }), {
                preserveScroll: true,
            }),
    };
}
