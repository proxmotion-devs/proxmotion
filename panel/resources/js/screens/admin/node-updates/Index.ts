import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { usePendingVisit } from '@/lib/pendingVisit';
import { index, read } from '@/routes/admin/node-updates';
import type { NodeStatus } from '@/types/admin';

/** Pending updates of one node, listed only (docs/adr/0099). */
export type NodeUpdateSummary = {
    uuid: string;
    name: string;
    cluster: string;
    status: NodeStatus;
    manager: string | null;
    debian: string | null;
    kernel: string | null;
    /** Installed but not running yet. */
    newer_kernel: string | null;
    error: string | null;
    /** Null until the sync has read the node. */
    pending: number | null;
    /** Counts by who publishes the package; `''` when unknown. */
    pending_by_origin: Record<string, number> | [];
    has_problems: boolean;
    refreshed_at: string | null;
    refresh_failed: boolean;
    read_at: string | null;
};
export type NodeUpdateDetails = NodeUpdateSummary & {
    updates: {
        name: string;
        title: string | null;
        /** Null for a package the update adds. */
        from: string | null;
        to: string | null;
        origin: string | null;
    }[];
    repositories: {
        name: string;
        origin: string | null;
        uris: string[];
        suites: string[];
        components: string[];
        is_enabled: boolean;
    }[];
    /** In Proxmox's words. */
    problems: string[];
};
export type Props = {
    clusters: {
        uuid: string;
        name: string;
        nodes: NodeUpdateSummary[];
        /** Packages its nodes run in different versions. */
        differences: {
            name: string;
            versions: { version: string; nodes: string[] }[];
        }[];
    }[];
    options: { uuid: string; name: string }[];
    cluster: string | null;
    node: NodeUpdateDetails | null;
};

export function useIndex(props: Readonly<Props>) {
    const { visit, busy } = usePendingVisit();
    const query = (node: string | null) => ({
        query: {
            ...(props.cluster ? { cluster: props.cluster } : {}),
            ...(node ? { node } : {}),
        },
    });
    const nodes = computed(() => props.clusters.flatMap((c) => c.nodes));

    return {
        selectCluster: (cluster: string) =>
            router.get(index(cluster ? { query: { cluster } } : undefined)),
        nodeLink: (uuid: string) => index(query(uuid)),
        closeLink: computed(() => index(query(null))),
        readAgain: () =>
            visit('read', read(), {
                data: props.cluster ? { cluster: props.cluster } : {},
            }),
        reading: computed(() => busy('read')),
        totals: computed(() => ({
            nodes: nodes.value.length,
            withUpdates: nodes.value.filter((n) => (n.pending ?? 0) > 0).length,
            waitingForRestart: nodes.value.filter((n) => n.newer_kernel).length,
        })),
        /** "Proxmox: 3, Debian: 2" */
        origins: (node: NodeUpdateSummary) =>
            Object.entries(node.pending_by_origin)
                .map(([name, count]) => `${name || '—'}: ${count}`)
                .join(', '),
    };
}
