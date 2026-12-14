import { setLayoutProps, useHttp, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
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
    const { start, stop } = usePoll(
        3000,
        { only: ['server', 'tasks', 'live', 'containerTemplates'] },
        { autoStart: false },
    );
    watch(hasRunningTask, (value) => (value ? start() : stop()), {
        immediate: true,
    });

    const elsewhere = computed(
        () => props.live?.vm === 'elsewhere' || props.live?.vm === 'moving',
    );
    const passwordRequest = useHttp();
    const revealedPassword = ref<string | null>(null);
    const passwordFailed = ref(false);
    watch(
        () => {
            const task = props.tasks.find(
                (item) => item.type === 'create' || item.type === 'reinstall',
            );
            return task ? `${task.uuid}:${task.status}` : null;
        },
        () => {
            revealedPassword.value = null;
        },
    );

    async function revealPassword() {
        passwordFailed.value = false;
        try {
            const response = (await passwordRequest.submit(
                password(props.server.uuid),
            )) as {
                password: string | null;
            };
            revealedPassword.value = response.password;
        } catch {
            passwordFailed.value = true;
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
