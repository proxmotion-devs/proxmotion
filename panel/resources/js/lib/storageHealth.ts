import { trans } from 'laravel-vue-i18n';
import type {
    HealthProblem,
    StatusTone,
    Storage,
    StorageHealth,
} from '@/types/admin';

/** Badge tone per health (docs/adr/0047). */
export const healthTone: Record<StorageHealth, StatusTone> = {
    ok: 'success',
    warning: 'warning',
    critical: 'danger',
    unknown: 'neutral',
};

/** Badge label per health (English keys, translated by StatusBadge). */
export const healthLabel: Record<StorageHealth, string> = {
    ok: 'Healthy',
    warning: 'Warning',
    critical: 'Critical',
    unknown: 'Unknown',
};

/** A problem in the reader's language. */
export function problemText(problem: HealthProblem): string {
    return trans(
        problem.message,
        Object.fromEntries(
            Object.entries(problem.replace).map(([key, value]) => [
                key,
                String(value),
            ]),
        ),
    );
}

/**
 * The share of a disk's rated life used, as Proxmox's GUI shows "Wearout":
 * the API's wearout is the life left.
 */
export function lifeUsed(wearout: number | null): number | null {
    return wearout === null ? null : 100 - wearout;
}

/** The problem a storage's used space raises (StorageHealthCheck): shown with its usage. */
export const SPACE_USED = ':percent% of its space is used.';

/** A thin pool's metadata filling up: also how full it is, not how healthy. */
export const METADATA_USED = ':percent% of its thin pool metadata is used.';

/**
 * How full a storage is, judged from its usage alone: also for storages the
 * panel does not use, whose stored health leaves space out (docs/adr/0047
 * revision). The stored problems win when there are any, as they keep the
 * hysteresis of the sync.
 */
export function usageProblems(
    storage: Pick<
        Storage,
        | 'health_problems'
        | 'used_bytes'
        | 'total_bytes'
        | 'metadata_used_bytes'
        | 'metadata_total_bytes'
    >,
    thresholds: { warning: number; critical: number },
): HealthProblem[] {
    const stored = storage.health_problems.filter(
        (problem) =>
            problem.message === SPACE_USED || problem.message === METADATA_USED,
    );

    if (stored.length > 0) {
        return stored;
    }

    const problems: HealthProblem[] = [];
    const judge = (
        used: number | null,
        total: number | null,
        message: string,
    ) => {
        if (used === null || total === null || total <= 0) {
            return;
        }

        const percent = Math.round((used / total) * 100);

        if (percent >= thresholds.warning) {
            problems.push({
                severity:
                    percent >= thresholds.critical ? 'critical' : 'warning',
                message,
                replace: { percent },
            });
        }
    };

    judge(storage.used_bytes, storage.total_bytes, SPACE_USED);
    judge(
        storage.metadata_used_bytes,
        storage.metadata_total_bytes,
        METADATA_USED,
    );

    return problems;
}

/** Proxmox not reaching a storage: shown with its name, as "Unavailable". */
export const UNAVAILABLE = 'Proxmox reports this storage as not available.';

/**
 * How the cluster page shows a storage (docs/adr/0047). Its health is only
 * what Proxmox measures about it: the state of its ZFS pool or of Ceph. A
 * directory, NFS, LVM or backup storage has no such state, so its health is
 * unknown, however much room it has. How full it is (space, thin pool
 * metadata) shows with its usage, and an unavailable storage with its name.
 * The stored health still counts all of them, for notifications.
 */
export function storageView(
    storage: Pick<Storage, 'health_problems' | 'pool_state' | 'is_available'>,
): {
    health: StorageHealth;
    problems: HealthProblem[];
    capacity: HealthProblem[];
    space: HealthProblem | null;
    unavailable: boolean;
} {
    const capacity = storage.health_problems.filter(
        (problem) =>
            problem.message === SPACE_USED || problem.message === METADATA_USED,
    );
    const problems = storage.health_problems.filter(
        (problem) =>
            problem.message !== SPACE_USED &&
            problem.message !== METADATA_USED &&
            problem.message !== UNAVAILABLE,
    );

    const health: StorageHealth = problems.some(
        (problem) => problem.severity === 'critical',
    )
        ? 'critical'
        : problems.length > 0
          ? 'warning'
          : storage.pool_state !== null
            ? 'ok'
            : 'unknown';

    return {
        health,
        problems,
        capacity,
        space:
            capacity.find((problem) => problem.message === SPACE_USED) ?? null,
        unavailable: !storage.is_available,
    };
}
