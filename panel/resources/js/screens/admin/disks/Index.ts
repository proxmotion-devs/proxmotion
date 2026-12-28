import { router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { index } from '@/routes/admin/node-disks';
import type { NodeDisk, Option, Paginated } from '@/types/admin';

export type DiskState = 'all' | 'attention' | 'new' | 'missing' | 'unread';
export type ListedDisk = NodeDisk & {
    node: { uuid: string; name: string; cluster: string };
};
export type Props = {
    disks: Paginated<ListedDisk>;
    counts: Record<DiskState, number>;
    filters: {
        state: DiskState;
        cluster: string | null;
        node: string | null;
        search: string | null;
    };
    clusters: Option[];
    /** The one node the list is limited to. */
    node: { uuid: string; name: string } | null;
    thresholds: { temperature_warning: number; temperature_critical: number };
};

/** English keys. */
const stateLabels: Record<DiskState, string> = {
    all: 'All',
    attention: 'Needs attention',
    new: 'New',
    missing: 'Missing',
    unread: 'SMART could not be read',
};

/** The physical disks of every node the administrator may see (docs/adr/0101). */
export function useDisks(props: Readonly<Props>) {
    // Select values are text; an empty one is no filter.
    const form = reactive({
        state: props.filters.state as string,
        cluster: props.filters.cluster ?? '',
        node: props.filters.node ?? '',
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
        form,
        apply,
        stateLabels,
        show: (state: DiskState) => {
            form.state = state;
            apply();
        },
        clearNode: () => {
            form.node = '';
            apply();
        },
    };
}
