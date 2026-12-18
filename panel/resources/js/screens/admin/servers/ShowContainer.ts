import { useServerActivity, useServerTab } from './activity';
import { setLayoutProps, useHttp } from '@inertiajs/vue3';
import { useTaskPolling } from '@/composables/useTaskPolling';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { index, password, show } from '@/routes/admin/servers';
import type { Option, ServerStatus, TaskProgress } from '@/types/admin';

export type Props = {
    server: {
        uuid: string;
        hostname: string;
        vmid: number;
        status: ServerStatus;
        busy: boolean;
        can_retry: boolean;
        can_terminate: boolean;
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

export type ContainerTab = 'overview' | 'tasks';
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
            value === 'overview' || value === 'tasks',
    );
    const tabs = [
        { value: 'overview', label: 'Overview' },
        { value: 'tasks', label: 'Tasks' },
    ] as const;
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
    // Fetched as JSON and kept only here, like the VM page: the password never
    // becomes a page prop, is dropped when the page or its server changes, and
    // a late answer for an earlier request is ignored.
    const passwordRequest = useHttp();
    const revealedPassword = ref<string | null>(null);
    const passwordFailed = ref(false);

    let generation = 0;
    const clearPassword = () => {
        generation++;
        revealedPassword.value = null;
        passwordFailed.value = false;
    };
    onBeforeUnmount(clearPassword);

    watch(
        () => {
            const task = props.tasks.find(
                (item) => item.type === 'create' || item.type === 'reinstall',
            );
            return task ? `${task.uuid}:${task.status}` : null;
        },
        clearPassword,
        { flush: 'sync' },
    );
    watch(() => props.server.uuid, clearPassword, { flush: 'sync' });

    async function revealPassword() {
        const request = ++generation;
        passwordFailed.value = false;
        try {
            const response = (await passwordRequest.submit(
                password(props.server.uuid),
            )) as {
                password: string | null;
            };
            if (request === generation)
                revealedPassword.value = response.password;
        } catch {
            if (request === generation) passwordFailed.value = true;
        }
    }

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
        passwordRequest,
        revealedPassword,
        passwordFailed,
        revealPassword,
    };
}
