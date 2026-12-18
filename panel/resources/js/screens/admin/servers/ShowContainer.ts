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

export function useShowContainer(props: Readonly<Props>) {
    setLayoutProps({
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: props.server.hostname, href: show(props.server.uuid) },
        ],
    });

    const tab = ref('overview');
    const hasRunningTask = computed(() =>
        props.tasks.some(
            (task) => task.status === 'queued' || task.status === 'running',
        ),
    );
    const busy = computed(() => props.server.busy || hasRunningTask.value);
    useTaskPolling(() => props.server.uuid, busy, [
        'server',
        'tasks',
        'live',
        'containerTemplates',
    ]);

    const elsewhere = computed(
        () => props.live?.vm === 'elsewhere' || props.live?.vm === 'moving',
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
    return {
        tab,
        busy,
        elsewhere,
        passwordRequest,
        revealedPassword,
        passwordFailed,
        revealPassword,
    };
}
