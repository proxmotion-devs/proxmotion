import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import type {
    ObservedAddressState,
    ObservedServer,
    StatusTone,
} from '@/types/admin';

export type ObservedAddressesProps = {
    /** Undefined while the guest agent is asked, null when it was not. */
    observed?: ObservedServer | null;
    /** Whether an address of a pool may be assigned now. */
    canAssign?: boolean;
};

const stateLabels: Record<ObservedAddressState, string> = {
    managed: 'Assigned here',
    unmanaged: 'Not assigned here',
    conflict: 'Belongs to another server',
    internal: 'Internal',
};

const stateTones: Record<ObservedAddressState, StatusTone> = {
    managed: 'success',
    unmanaged: 'warning',
    conflict: 'danger',
    internal: 'neutral',
};

/** What the guest agent reports from inside the server (docs/adr/0089); shown only. */
export function useObservedAddresses(props: Readonly<ObservedAddressesProps>) {
    const { formatDateTime } = useDateTime();
    const loading = ref(false);
    const reload = () => {
        if (loading.value) return;
        loading.value = true;
        router.reload({
            only: ['observed'],
            onFinish: () => (loading.value = false),
        });
    };

    return {
        loading,
        reload,
        stateLabels,
        stateTones,
        formatDateTime,
        /** Addresses that need a look: not the panel's, someone else's, or missing inside. */
        problems: computed(
            () =>
                (props.observed?.missing.length ?? 0) +
                (props.observed?.interfaces ?? [])
                    .flatMap((item) => item.addresses)
                    .filter((address) =>
                        ['unmanaged', 'conflict'].includes(address.state),
                    ).length,
        ),
    };
}
