import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useDateTime } from '@/composables/useDateTime';
import { confirmsHostname } from '@/lib/hostname';
import {
    destroy as destroyRoute,
    rollback as rollbackRoute,
    store as storeRoute,
} from '@/routes/admin/servers/snapshots';
import type { ServerSnapshot, ServerSnapshots } from '@/types/admin';
import { router } from '@inertiajs/vue3';

export type ServerSnapshotsProps = {
    server: string;
    hostname: string;
    snapshots: ServerSnapshots;
    /** A snapshot task is queued or running. */
    busy?: boolean;
    disabled?: boolean;
};
/**
 * Snapshots of a server's disk and configuration, without RAM
 * (docs/adr/0051 §3), on their own tab of the server page. Taking, rolling
 * back and deleting are tasks; the list follows once they succeeded. A
 * rollback is confirmed by typing the hostname, like a reinstall.
 */
export function useServerSnapshots(props: Readonly<ServerSnapshotsProps>) {
    const server = props.server;
    const blocked = () =>
        props.server !== server || props.disabled || props.busy;

    const { formatDateTime } = useDateTime();

    const items = computed(() => props.snapshots.items);
    const full = computed(() => items.value.length >= props.snapshots.slots);

    const takeForm = useForm({ label: '' });
    const taking = ref(false);

    const openTake = () => {
        takeForm.reset();
        takeForm.clearErrors();
        taking.value = true;
    };

    const take = () => {
        if (
            blocked() ||
            full.value ||
            props.snapshots.unavailable !== null ||
            takeForm.processing
        )
            return;
        takeForm.submit(storeRoute(props.server), {
            preserveScroll: true,
            onSuccess: () => (taking.value = false),
        });
    };

    const rollbackForm = useForm({ confirm_hostname: '' });
    const rollingBack = ref<ServerSnapshot | null>(null);
    const rollbackOpen = computed({
        get: () => rollingBack.value !== null,
        set: (open: boolean) => {
            if (!open) {
                rollingBack.value = null;
            }
        },
    });

    const startRollback = (snapshot: ServerSnapshot) => {
        if (snapshot.rollback_blocked) return;
        rollbackForm.reset();
        rollbackForm.clearErrors();
        rollingBack.value = snapshot;
    };

    const rollback = () => {
        const snapshot = rollingBack.value;

        if (
            snapshot &&
            !blocked() &&
            !rollbackForm.processing &&
            confirmsHostname(rollbackForm.confirm_hostname, props.hostname) &&
            items.value.some((item) => item.id === snapshot.id)
        ) {
            rollbackForm.submit(
                rollbackRoute({ server: props.server, snapshot: snapshot.id }),
                {
                    preserveScroll: true,
                    onSuccess: () => (rollingBack.value = null),
                },
            );
        }
    };

    const remove = (id: string, finish: () => void) => {
        if (blocked() || !items.value.some((item) => item.id === id))
            return finish();
        router.visit(destroyRoute({ server, snapshot: id }), {
            preserveScroll: true,
            onFinish: finish,
        });
    };
    return {
        items,
        full,
        takeForm,
        taking,
        openTake,
        take,
        rollbackForm,
        rollingBack,
        rollbackOpen,
        startRollback,
        rollback,
        formatDateTime,
        confirmsHostname,
        remove,
    };
}
