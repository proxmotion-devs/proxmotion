import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { backupMarks } from '@/lib/backupCondition';
import {
    BACKUP_SCHEDULE_LABELS,
    type BackupSchedule,
} from '@/lib/backupSchedules';
import { percentage } from '@/lib/format';
import { index } from '@/routes/admin/server-backups';
import type { BackupCondition, Option, Paginated } from '@/types/admin';

type State = 'all' | 'failed' | 'missing' | 'unverified' | 'terminated';
type Place = { uuid: string; name: string };

export type ListedBackup = BackupCondition & {
    id: string;
    server: { uuid: string; hostname: string; terminated: boolean };
    cluster: Place;
    storage: string;
    kind: 'manual' | 'scheduled';
    label: string | null;
    os_template: string | null;
    size_bytes: number | null;
    created_at: string | null;
    unrestorable_reason: string | null;
};

export type BackupStorage = {
    name: string;
    type: string;
    cluster: Place;
    /** Null for a shared storage. */
    node: Place | null;
    /** Proxmox Backup Server: datastore and namespace. */
    datastore: string | null;
    available: boolean;
    use_for_backups: boolean;
    total_bytes: number | null;
    used_bytes: number | null;
    backups: number;
    backup_bytes: number;
    checked_at: string | null;
};

export type Props = {
    backups: Paginated<ListedBackup>;
    counts: Record<State, number>;
    storages: BackupStorage[];
    /** Servers whose schedule fell behind. */
    late: Paginated<{
        uuid: string;
        hostname: string;
        schedule: BackupSchedule;
        last_at: string | null;
    }>;
    filters: {
        state: State;
        cluster: string | null;
        storage: string | null;
        search: string | null;
    };
    clusters: Option[];
};

const stateLabels: Record<State, string> = {
    all: 'All',
    failed: 'Verification failed',
    missing: 'Missing',
    unverified: 'Not verified',
    terminated: 'Of terminated servers',
};

export function useBackupOverview(props: Readonly<Props>) {
    const form = reactive({
        state: props.filters.state as string,
        cluster: props.filters.cluster ?? '',
        storage: props.filters.storage ?? '',
        search: props.filters.search ?? '',
    });
    const apply = () =>
        router.visit(
            index({
                query: Object.fromEntries(
                    Object.entries(form)
                        .map(([key, value]) => [key, value.trim()])
                        .filter(
                            ([key, value]) =>
                                value !== '' &&
                                !(key === 'state' && value === 'all'),
                        ),
                ),
            }),
            { preserveScroll: true, preserveState: true },
        );

    return {
        rows: computed(() =>
            props.backups.data.map((backup) => ({
                ...backup,
                marks: backupMarks(backup),
            })),
        ),
        storages: computed(() =>
            props.storages.map((storage) => ({
                ...storage,
                percent: percentage(storage.used_bytes, storage.total_bytes),
            })),
        ),
        storageNames: computed(() => [
            ...new Set(props.storages.map((storage) => storage.name)),
        ]),
        scheduleLabels: BACKUP_SCHEDULE_LABELS,
        stateLabels,
        form,
        apply,
        show: (state: State) => {
            form.state = state;
            apply();
        },
    };
}
