import { useServerActivity, useServerTab } from './activity';
import { setLayoutProps } from '@inertiajs/vue3';
import { useTaskPolling } from '@/composables/useTaskPolling';
import { computed, watch } from 'vue';
import { index, show } from '@/routes/admin/servers';
import type { Option, ServerStatus, TaskProgress } from '@/types/admin';

export type Props = {
    /** Staff notes (docs/adr/0091). */
    notes?: import('@/types/admin').InternalNote[];
    server: {
        uuid: string;
        hostname: string;
        vmid: number;
        status: ServerStatus;
        busy: boolean;
        can_retry: boolean;
        can_terminate: boolean;
        node_lost?: boolean;
        has_password: boolean;
        archive: string | null;
        billing_system: string | null;
        cluster: string;
        node: string;
        location: string;
        storage: string | null;
        cpu_cores: number;
        memory_mib: number;
        disk_mib: number;
        addresses: string[];
    };
    tasks: TaskProgress[];
    containerTemplates: Option[];
    live?: {
        power: string | null;
        vm: 'present' | 'missing' | 'elsewhere' | 'moving';
        node: string | null;
    };
};

export type ContainerTab = 'overview' | 'notes' | 'tasks';
export function useContainerDetails(props: Readonly<Props>) {
    const uuid = computed(() => props.server.uuid);
    const title = computed(() => props.server.hostname);
    watch(
        [uuid, title],
        () =>
            setLayoutProps({
                breadcrumbs: [
                    { title: 'Servers', href: index() },
                    { title: title.value, href: show(uuid.value) },
                ],
            }),
        { immediate: true },
    );
    const tab = useServerTab<ContainerTab>(
        () => uuid.value,
        'overview',
        (value): value is ContainerTab =>
            value === 'overview' ||
            (value === 'notes' && props.notes !== undefined) ||
            value === 'tasks',
    );
    const tabs: { value: ContainerTab; label: string }[] = [
        { value: 'overview', label: 'Overview' },
        ...(props.notes
            ? [{ value: 'notes' as ContainerTab, label: 'Notes' }]
            : []),
        { value: 'tasks', label: 'Tasks' },
    ];
    const { busy, busyReason, runningTasks } = useServerActivity(props);
    useTaskPolling(() => uuid.value, busy, [
        'server',
        'tasks',
        'live',
        'containerTemplates',
    ]);
    const vmState = computed(() => props.live?.vm ?? null);
    const elsewhere = computed(
        () => vmState.value === 'elsewhere' || vmState.value === 'moving',
    );
    const power = computed(() => props.live?.power);
    const blocked = computed(() => busy.value || vmState.value !== 'present');
    const notice = computed<{
        label: string;
        params: Record<string, string>;
    } | null>(() => {
        if (vmState.value === 'moving')
            return {
                label: 'Move not finished',
                params: {} as Record<string, string>,
            };
        if (vmState.value === 'missing')
            return {
                label: 'Proxmox could not find this container in the cluster.',
                params: {} as Record<string, string>,
            };
        if (vmState.value === 'elsewhere')
            return {
                label: 'Proxmox reports this container on :node.',
                params: { node: props.live?.node ?? '' },
            };
        return null;
    });
    return {
        uuid,
        title,
        tab,
        tabs,
        busy,
        busyReason,
        runningTasks,
        vmState,
        power,
        blocked,
        elsewhere,
        notice,
    };
}
