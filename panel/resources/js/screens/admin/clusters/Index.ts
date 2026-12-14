import { ref } from 'vue';
import { useClusterSync } from '@/composables/useClusterSync';
import { useDateTime } from '@/composables/useDateTime';
import type { Cluster, LocationOption } from '@/types/admin';

export type Props = { clusters: Cluster[]; locations: LocationOption[] };

export function useIndex() {
    const { formatDateTime } = useDateTime();
    const dialogOpen = ref(false);
    const { syncing, startSync } = useClusterSync();
    return { formatDateTime, dialogOpen, syncing, startSync };
}
