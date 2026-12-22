import { serverNow } from '@/lib/serverClock';
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const labels = {
    connecting: 'Connecting…',
    connected: 'Connected',
    disconnected: 'Disconnected',
    idle: 'Disconnected after inactivity',
    failed: 'Not connected',
} as const;
export type ConsoleState = keyof typeof labels;
type Grant = { url: string; expires_at: string };
export type ConsoleProps<T extends Grant = Grant> = {
    server: { uuid: string; hostname: string | null };
    console: T | null;
    error: string | null;
    idleMinutes: number;
    backUrl: string | null;
};

type EndState = Exclude<ConsoleState, 'connecting' | 'connected'>;
type Session<T> = {
    grant: T;
    screen: HTMLElement;
    current: () => boolean;
    connected: () => void;
    end: (state: EndState) => void;
    cleanup: (dispose: () => void) => void;
};

/** The URL carries a single-use ticket. Only a fresh ticket can start a new transport. */
export function useConsoleSession<T extends Grant>(
    props: Readonly<ConsoleProps<T> & { recovery?: boolean }>,
    open: (session: Session<T>) => Promise<void>,
) {
    const page = usePage();
    const branding = computed(() => page.props.branding);
    const screen = ref<HTMLElement>();
    const container = ref<HTMLElement>();
    const state = ref<ConsoleState>('failed');
    const reloading = ref(false);
    let disposed = false;
    let generation = 0;
    let previous: string | undefined;
    let expiry: ReturnType<typeof setTimeout> | undefined;
    let release: (() => void) | undefined;

    function close(reason: EndState) {
        generation++;
        clearTimeout(expiry);
        const dispose = release;
        release = undefined;
        state.value = reason;
        dispose?.();
    }

    function connect() {
        close('failed');
        const grant = props.console;
        const element = screen.value;
        if (disposed || !element || !grant?.url || grant.url === previous)
            return;
        previous = grant.url;
        const deadline = Date.parse(grant.expires_at);
        if (!Number.isFinite(deadline) || deadline <= serverNow()) return;
        const id = generation;
        function end(reason: EndState) {
            if (id === generation) close(reason);
        }
        function current() {
            if (id !== generation) return false;
            if (serverNow() >= deadline) {
                end('disconnected');
                return false;
            }
            return true;
        }
        state.value = 'connecting';
        expiry = setTimeout(() => end('disconnected'), deadline - serverNow());
        void open({
            grant,
            screen: element,
            current,
            end,
            connected: () => {
                if (current()) state.value = 'connected';
            },
            cleanup: (dispose) => {
                release = dispose;
            },
        }).catch(() => end('failed'));
    }

    onMounted(() => {
        watch(
            [
                () => props.server.uuid,
                () => props.backUrl,
                () => props.recovery,
                () => props.console?.url,
                () => props.console?.expires_at,
                screen,
            ],
            connect,
            { immediate: true, flush: 'post' },
        );
    });
    onBeforeUnmount(() => {
        disposed = true;
        close('disconnected');
    });

    const canReconnect = computed(
        () =>
            !reloading.value &&
            state.value !== 'connected' &&
            state.value !== 'connecting',
    );
    function reconnect() {
        if (disposed || !canReconnect.value) return;
        reloading.value = true;
        router.reload({
            only: ['console', 'error'],
            onFinish: () => {
                reloading.value = false;
            },
        });
    }
    function toggleFullscreen() {
        if (document.fullscreenElement)
            document.exitFullscreen?.().catch(() => {});
        else container.value?.requestFullscreen?.().catch(() => {});
    }
    return {
        screen,
        container,
        branding,
        state,
        stateLabels: labels,
        reloading,
        canReconnect,
        reconnect,
        toggleFullscreen,
        disconnect: () => close('disconnected'),
    };
}
