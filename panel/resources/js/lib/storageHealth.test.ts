import { describe, expect, it, vi } from 'vite-plus/test';
import {
    lifeUsed,
    METADATA_USED,
    problemText,
    SPACE_USED,
    storageView,
    usageProblems,
    UNAVAILABLE,
} from '@/lib/storageHealth';
import type { HealthProblem } from '@/types/admin';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string>) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

const full: HealthProblem = {
    severity: 'critical',
    message: SPACE_USED,
    replace: { percent: 95 },
};
const metadata: HealthProblem = {
    severity: 'warning',
    message: METADATA_USED,
    replace: { percent: 85 },
};
const unavailable: HealthProblem = {
    severity: 'critical',
    message: UNAVAILABLE,
    replace: {},
};
const degraded: HealthProblem = {
    severity: 'warning',
    message: 'Its ZFS pool is :state.',
    replace: { state: 'DEGRADED' },
};

describe('storageHealth', () => {
    it('fills in the placeholders of a problem', () => {
        expect(problemText(full)).toBe('95% of its space is used.');
    });

    it('turns the life left into the life used', () => {
        expect(lifeUsed(97)).toBe(3);
        expect(lifeUsed(null)).toBeNull();
    });

    it('knows the health only of what Proxmox measures', () => {
        // A directory, NFS or LVM thin storage: only how full it is is known.
        expect(
            storageView({
                health_problems: [full, metadata],
                pool_state: null,
                is_available: true,
            }),
        ).toEqual({
            health: 'unknown',
            problems: [],
            capacity: [full, metadata],
            space: full,
            unavailable: false,
        });

        // A ZFS pool or Ceph has a state.
        expect(
            storageView({
                health_problems: [full],
                pool_state: 'ONLINE',
                is_available: true,
            }).health,
        ).toBe('ok');
        expect(
            storageView({
                health_problems: [degraded],
                pool_state: 'DEGRADED',
                is_available: true,
            }),
        ).toMatchObject({ health: 'warning', problems: [degraded] });
    });

    it('shows an unavailable storage as unavailable, not as unhealthy', () => {
        expect(
            storageView({
                health_problems: [unavailable],
                pool_state: null,
                is_available: false,
            }),
        ).toMatchObject({ health: 'unknown', problems: [], unavailable: true });
    });

    it('judges usage also for storages the panel does not use', () => {
        const storage = {
            health_problems: [],
            used_bytes: 95,
            total_bytes: 100,
            metadata_used_bytes: null,
            metadata_total_bytes: null,
        };
        const thresholds = { warning: 85, critical: 95 };

        expect(usageProblems(storage, thresholds)).toEqual([
            {
                severity: 'critical',
                message: SPACE_USED,
                replace: { percent: 95 },
            },
        ]);
        expect(
            usageProblems({ ...storage, used_bytes: 50 }, thresholds),
        ).toEqual([]);
        expect(
            usageProblems(
                {
                    ...storage,
                    used_bytes: 1,
                    metadata_used_bytes: 9,
                    metadata_total_bytes: 10,
                },
                thresholds,
            ),
        ).toEqual([
            {
                severity: 'warning',
                message: METADATA_USED,
                replace: { percent: 90 },
            },
        ]);
    });
});
