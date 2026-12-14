import { router, usePage } from '@inertiajs/vue3';
import { FitAddon } from '@xterm/addon-fit';
import { Terminal } from '@xterm/xterm';

import '@xterm/xterm/css/xterm.css';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

export type Props = {
    server: { uuid: string; hostname: string | null };
    console: { url: string; expires_at: string } | null;
    error: string | null;
    idleMinutes: number;
    backUrl: string;
    recovery?: boolean;
};

export function useTerminal(props: Readonly<Props>) {
    const screen = ref<HTMLElement>();
    const container = ref<HTMLElement>();
    const state = ref<
        'connecting' | 'connected' | 'disconnected' | 'idle' | 'failed'
    >('connecting');
    const terminalFailure = ref(false);
    const reloading = ref(false);
    const page = usePage();
    const branding = computed(() => page.props.branding);
    const stateLabels = {
        connecting: 'Connecting…',
        connected: 'Connected',
        disconnected: 'Disconnected',
        idle: 'Disconnected after inactivity',
        failed: 'Not connected',
    };
    const encoder = new TextEncoder();
    let socket: WebSocket | null = null;
    let terminal: Terminal | null = null;
    let observer: ResizeObserver | null = null;
    let refresh: ReturnType<typeof setInterval> | undefined;

    function disconnect() {
        const current = socket;
        socket = null;
        current?.close();
        clearInterval(refresh);
        observer?.disconnect();
        terminal?.dispose();
        terminal = null;
    }

    function connect() {
        disconnect();
        terminalFailure.value = false;

        if (!props.console || !screen.value) {
            state.value = 'failed';
            return;
        }

        state.value = 'connecting';
        const client = new WebSocket(props.console.url, 'binary');
        client.binaryType = 'arraybuffer';
        socket = client;
        const display = new Terminal({ cursorBlink: true, scrollback: 2000 });
        terminal = display;
        const fit = new FitAddon();
        display.loadAddon(fit);
        display.open(screen.value);
        let lastInput = Date.now();

        const resize = () => {
            if (client.readyState === WebSocket.OPEN) {
                client.send(`1:${display.cols}:${display.rows}:`);
            }
        };
        display.onResize(resize);
        observer = new ResizeObserver(() => fit.fit());
        observer.observe(screen.value);
        display.onData((input) => {
            if (client.readyState === WebSocket.OPEN) {
                lastInput = Date.now();
                client.send(`0:${encoder.encode(input).length}:${input}`);
            }
        });

        client.onopen = () => {
            if (socket !== client) return;
            state.value = 'connected';
            lastInput = Date.now();
            fit.fit();
            resize();
            display.focus();
            refresh = setInterval(() => {
                if (Date.now() - lastInput >= props.idleMinutes * 60_000) {
                    state.value = 'idle';
                    disconnect();
                } else if (client.readyState === WebSocket.OPEN) {
                    client.send('2');
                }
            }, 15_000);
        };
        client.onmessage = ({ data }: MessageEvent<ArrayBuffer | string>) => {
            if (socket === client) {
                display.write(
                    typeof data === 'string' ? data : new Uint8Array(data),
                );
            }
        };
        client.onclose = ({ code }) => {
            if (socket !== client) return;
            socket = null;
            clearInterval(refresh);
            observer?.disconnect();
            terminalFailure.value =
                code === 4003 || state.value === 'connecting';
            state.value = terminalFailure.value ? 'failed' : 'disconnected';
        };
    }

    function reconnect() {
        reloading.value = true;
        router.reload({
            only: ['console', 'error'],
            onFinish: () => (reloading.value = false),
        });
    }

    function toggleFullscreen() {
        if (document.fullscreenElement) {
            // Refused (e.g. not allowed by the browser): nothing to do.
            document.exitFullscreen().catch(() => {});
        } else {
            container.value?.requestFullscreen().catch(() => {});
        }
    }

    onMounted(connect);
    onBeforeUnmount(disconnect);
    watch(() => props.console, connect);
    return {
        screen,
        container,
        state,
        terminalFailure,
        reloading,
        branding,
        stateLabels,
        reconnect,
        toggleFullscreen,
    };
}
