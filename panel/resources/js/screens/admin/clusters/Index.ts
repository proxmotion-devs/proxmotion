import { ref } from 'vue';
import { useClusterSync } from '@/composables/useClusterSync';
import { useDateTime } from '@/composables/useDateTime';
import type { Cluster, LocationOption } from '@/types/admin';

/** A node removed from the panel, alone or with its cluster (docs/adr/0057). */
export type RemovedNode = {
    uuid: string;
    name: string;
    address: string | null;
    cluster: string;
    cluster_removed: boolean;
    location: string;
    servers: number;
    last_seen_at: string | null;
    removed_at: string | null;
};

export type Props = {
    clusters: Cluster[];
    locations: LocationOption[];
    removedNodes?: RemovedNode[];
};

export function useIndex() {
    const { formatDateTime } = useDateTime();
    const dialogOpen = ref(false);
    const { syncing, startSync } = useClusterSync();
    return { formatDateTime, dialogOpen, syncing, startSync };
}
