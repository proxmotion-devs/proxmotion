import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { healthLabel, healthTone, problemText } from '@/lib/storageHealth';
import { index } from '@/routes/admin/storage';
import type { HealthProblem, StorageHealth } from '@/types/admin';

/** One storage; a shared one once per cluster. */
export type StorageRow = {
    id: number;
    name: string;
    type: string;
    shared: boolean;
    cluster: { uuid: string; name: string };
    node: { uuid: string; name: string } | null;
    available: boolean;
    total_bytes: number | null;
    used_bytes: number | null;
    allocated_bytes: number;
    servers: number;
    /** Another storage on the same file system: its space counts there. */
    same_as: string | null;
    /** False while no node that reaches it is online: the figures are old. */
    current: boolean;
    health: StorageHealth;
    health_problems: HealthProblem[];
    /** By the growth of the last 90 days; null: no storage of the forecast. */
    forecast: 'insufficient' | 'full' | 'steady' | 'growing' | null;
    full_in_days: number | null;
    href: string;
};

type SectionKey = 'disks' | 'pools' | 'network' | 'san' | 'ceph' | 'backups';

export type StorageSection = {
    key: SectionKey;
    count: number;
    attention: number;
    href: string;
};

/** Something wrong with a storage or a part below it. */
export type StorageTrouble = {
    section: SectionKey | 'storages';
    name: string;
    place: string;
    health: StorageHealth;
    problems: HealthProblem[];
    href: string;
};

export type Props = {
    totals: {
        storages: number;
        total_bytes: number;
        used_bytes: number;
        free_bytes: number;
        servers: number;
        allocated_bytes: number;
        disks: number;
        disk_bytes: number;
    };
    storages: StorageRow[];
    troubles: StorageTrouble[];
    trouble_count: number;
    sections: StorageSection[];
    history: { day: string; used_bytes: number; total_bytes: number }[];
    filters: { cluster: string | null; node: string | null };
    clusters: { value: string; label: string }[];
    node: { uuid: string; name: string } | null;
};

const sectionLabels: Record<StorageTrouble['section'], string> = {
    storages: 'Storages',
    disks: 'Physical disks',
    pools: 'Storage pools',
    network: 'Network storage',
    san: 'SAN storage',
    ceph: 'Ceph',
    backups: 'Server backups',
};

const share = (used: number | null, total: number | null) =>
    used === null || !total ? null : (used / total) * 100;

function outlook(row: StorageRow): string | null {
    switch (row.forecast) {
        case 'full':
            return trans('Full');
        case 'steady':
            return trans('Not growing');
        case 'growing':
            return row.full_in_days === null
                ? trans('Full in more than 2 years')
                : trans('Full in about :days days', {
                      days: String(row.full_in_days),
                  });
        case 'insufficient':
            return trans('Not enough data yet');
        default:
            return null;
    }
}

const WIDTH = 600;
const HEIGHT = 120;

/** The space of all listed storages by day, as SVG paths; null with less than two days. */
function chartOf(history: Props['history']) {
    if (history.length < 2) return null;
    const time = (day: string) => Date.parse(`${day}T00:00:00Z`);
    const start = time(history[0].day);
    const span = time(history[history.length - 1].day) - start;
    const top = Math.max(1, ...history.map((point) => point.total_bytes));
    const line = (value: (point: Props['history'][number]) => number) =>
        history
            .map((point, i) => {
                const x = ((time(point.day) - start) / span) * WIDTH;
                const y = HEIGHT - (value(point) / top) * HEIGHT;
                return `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`;
            })
            .join('');
    const used = line((point) => point.used_bytes);

    return {
        width: WIDTH,
        height: HEIGHT,
        used,
        area: `${used}L${WIDTH} ${HEIGHT}L0 ${HEIGHT}Z`,
        total: line((point) => point.total_bytes),
        first: history[0],
        last: history[history.length - 1],
    };
}

/** Every storage with its parts, troubles and history (docs/adr/0108). */
export function useStorageCenter(props: Readonly<Props>) {
    const rows = computed(() =>
        props.storages.map((row) => ({
            ...row,
            percent: share(row.used_bytes, row.total_bytes),
            outlook: outlook(row),
        })),
    );
    const totalPercent = computed(() =>
        share(props.totals.used_bytes, props.totals.total_bytes),
    );
    const sections = computed(() =>
        props.sections.map((section) => ({
            ...section,
            label: sectionLabels[section.key],
        })),
    );
    const troubles = computed(() =>
        props.troubles.map((trouble) => ({
            ...trouble,
            label: sectionLabels[trouble.section],
        })),
    );
    const chart = computed(() => chartOf(props.history));

    const visit = (cluster: string) =>
        router.visit(index(cluster ? { query: { cluster } } : undefined), {
            preserveState: true,
        });

    return {
        rows,
        totalPercent,
        sections,
        troubles,
        chart,
        healthLabel,
        healthTone,
        problemText,
        /** '' shows every cluster. */
        showCluster: visit,
    };
}
