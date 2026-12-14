import type { Drift, Paginated } from '@/types/admin';

export type Props = {
    drifts: Paginated<Drift>;
    /** Ignored drifts that still last, newest first. */
    ignored: Drift[];
};
