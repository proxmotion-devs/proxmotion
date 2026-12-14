<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Maximize, RotateCcw } from '@lucide/vue';
import { FitAddon } from '@xterm/addon-fit';
import { Terminal } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import BrandMark from '@/components/BrandMark.vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    server: { uuid: string; hostname: string | null };
    console: { url: string; expires_at: string } | null;
    error: string | null;
    idleMinutes: number;
    backUrl: string;
    recovery?: boolean;
}>();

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
        terminalFailure.value = code === 4003 || state.value === 'connecting';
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
</script>

<template>
    <Head
        :title="
            recovery
                ? $t('Recovery console')
                : (server.hostname ?? $t('Console'))
        "
    />
    <div ref="container" class="flex h-dvh flex-col bg-black text-white">
        <header
            class="flex flex-wrap items-center gap-2 border-b border-white/10 bg-neutral-900 px-3 py-2"
        >
            <Link
                :href="backUrl"
                class="inline-flex items-center gap-1 text-sm text-neutral-300 hover:text-white"
            >
                <ArrowLeft class="size-4" />
                {{ $t('Back') }}
            </Link>
            <span
                class="inline-flex items-center gap-2 text-sm text-neutral-300"
            >
                <BrandMark class="size-6 fill-current text-white" />
                <span class="max-sm:sr-only">{{ branding.name }}</span>
            </span>
            <span class="font-mono text-sm font-semibold">{{
                server.hostname
            }}</span>
            <span v-if="recovery" class="text-sm text-neutral-300">{{
                $t('Recovery console')
            }}</span>
            <span
                class="rounded px-2 py-0.5 text-xs"
                :class="
                    state === 'connected'
                        ? 'bg-emerald-600/30 text-emerald-300'
                        : 'bg-neutral-700 text-neutral-300'
                "
                role="status"
            >
                {{ $t(stateLabels[state]) }}
            </span>
            <div class="ml-auto flex flex-wrap gap-2">
                <Button size="sm" variant="secondary" @click="toggleFullscreen">
                    <Maximize class="size-4" />
                    {{ $t('Full screen') }}
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="
                        reloading ||
                        state === 'connecting' ||
                        state === 'connected'
                    "
                    @click="reconnect"
                >
                    <RotateCcw class="size-4" />
                    {{ $t('Reconnect') }}
                </Button>
            </div>
        </header>
        <p
            v-if="error || terminalFailure"
            class="m-4 rounded border border-red-500/40 bg-red-950 p-3 text-sm text-red-200"
            role="alert"
        >
            {{
                error ??
                $t(
                    'The LXC terminal connection failed. Check the console proxy and verify that the Proxmox node accepts console sessions with this API token.',
                )
            }}
        </p>
        <p
            v-if="recovery && state === 'connected'"
            class="border-b border-white/10 px-3 py-2 text-sm text-neutral-300"
        >
            {{
                $t(
                    'Run passwd to choose a new root password. Type exit to close the root shell when finished.',
                )
            }}
        </p>
        <div ref="screen" class="min-h-0 flex-1 overflow-hidden p-2" />
    </div>
</template>
