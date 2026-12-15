import { router, usePage } from '@inertiajs/vue3';
import type RFB from '@novnc/novnc';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import {
    type ConsoleKeyboard,
    textToKeyPresses,
    XK_ISO_LEVEL3_SHIFT,
    XK_SHIFT_L,
} from '@/lib/keysyms';

export type ConsoleState =
    | 'connecting'
    | 'connected'
    | 'disconnected'
    | 'idle'
    | 'failed';
export type Props = {
    // null for a visitor without a console grant (CustomerConsoleController).
    server: { uuid: string; hostname: string | null };
    console: { url: string; password: string; expires_at: string } | null;
    error: string | null;
    idleMinutes: number;
    keyboard?: ConsoleKeyboard;
    /** null on the customer console opened from the billing system */
    backUrl: string | null;
};

export function useShow(props: Readonly<Props>) {
    // The only page customers see (docs/adr/0007): it carries the branding of
    // Panel settings and where to get help (docs/adr/0053).
    const page = usePage();
    const branding = computed(() => page.props.branding);
    // Only for customers: administrators come from the panel (backUrl).
    const supportHref = computed(() => {
        if (props.backUrl !== null) {
            return null;
        }

        return (
            branding.value.support_url ??
            (branding.value.support_email
                ? `mailto:${branding.value.support_email}`
                : null)
        );
    });

    // A page opens in a new tab, beside the console; an email address in the mail client.
    const supportTarget = computed(() =>
        branding.value.support_url ? '_blank' : undefined,
    );

    const screen = ref<HTMLElement>();
    const container = ref<HTMLElement>();
    const rfb = shallowRef<RFB | null>(null);
    const state = ref<ConsoleState>(props.console ? 'connecting' : 'failed');
    const showPaste = ref(false);
    const pasteText = ref('');
    const typing = ref(false);
    const keyboard = ref<ConsoleKeyboard>(props.keyboard ?? 'us');
    const inputMessage = ref<string | null>(null);

    const STATE_LABELS: Record<ConsoleState, string> = {
        connecting: 'Connecting…',
        connected: 'Connected',
        disconnected: 'Disconnected',
        idle: 'Disconnected after inactivity',
        failed: 'Not connected',
    };

    let lastActivity = Date.now();
    let idleTimer: ReturnType<typeof setInterval> | undefined;
    let unmounted = false;
    // Each connect() counts up, so one still loading noVNC gives way to a newer one.
    let connectSeq = 0;

    const markActive = () => {
        lastActivity = Date.now();
    };

    async function connect(): Promise<void> {
        const seq = ++connectSeq;
        disconnect();

        if (!props.console || !screen.value) {
            state.value = 'failed';

            return;
        }

        state.value = 'connecting';
        markActive();

        let Rfb: typeof RFB;

        try {
            // Loaded on demand: noVNC is large and only needed on this page.
            ({ default: Rfb } = await import('@novnc/novnc'));
        } catch {
            if (!unmounted && seq === connectSeq) {
                state.value = 'failed';
            }

            return;
        }

        // Unmounted, or a newer connect() (a reconnect) started meanwhile: only
        // the newest one opens a session.
        if (
            unmounted ||
            seq !== connectSeq ||
            !props.console ||
            !screen.value
        ) {
            return;
        }

        const client = new Rfb(screen.value, props.console.url, {
            credentials: { password: props.console.password },
            wsProtocols: ['binary'],
        });

        client.scaleViewport = true;
        client.background = '#000';
        client.addEventListener('connect', () => {
            state.value = 'connected';
            client.focus();
        });
        client.addEventListener('disconnect', () => {
            // Ignore the old client closing after a reconnect or an idle disconnect.
            if (rfb.value !== client) {
                return;
            }

            if (state.value !== 'idle') {
                state.value = 'disconnected';
            }

            rfb.value = null;
        });
        client.addEventListener('credentialsrequired', () => {
            client.sendCredentials({ password: props.console?.password });
        });

        rfb.value = client;
    }

    function disconnect(): void {
        const client = rfb.value;
        rfb.value = null;
        client?.disconnect();
    }

    /** Each reconnect opens a new session (and ends the previous one). */
    function reconnect(): void {
        router.reload({ only: ['console', 'error'] });
    }

    function sendCtrlAltDel(): void {
        rfb.value?.sendCtrlAltDel();
        rfb.value?.focus();
    }

    async function typeText(): Promise<void> {
        const client = rfb.value;

        if (!client || typing.value || state.value !== 'connected') {
            return;
        }

        inputMessage.value = null;
        const presses = textToKeyPresses(pasteText.value, keyboard.value);
        if (presses === null) {
            inputMessage.value =
                'Some characters are unavailable on this keyboard. Use the guest clipboard.';
            return;
        }

        typing.value = true;

        try {
            for (const { keysym, code, shift, altGr } of presses) {
                if (rfb.value !== client || state.value !== 'connected') {
                    return;
                }

                if (shift) {
                    client.sendKey(XK_SHIFT_L, 'ShiftLeft', true);
                }
                if (altGr) {
                    client.sendKey(XK_ISO_LEVEL3_SHIFT, 'AltRight', true);
                }
                try {
                    client.sendKey(keysym, code);
                } finally {
                    if (altGr) {
                        client.sendKey(XK_ISO_LEVEL3_SHIFT, 'AltRight', false);
                    }
                    if (shift) {
                        client.sendKey(XK_SHIFT_L, 'ShiftLeft', false);
                    }
                }

                // Some guests drop keys that arrive too fast.
                await new Promise((resolve) => setTimeout(resolve, 10));
            }

            pasteText.value = '';
            showPaste.value = false;
            markActive();
            client.focus();
        } finally {
            typing.value = false;
        }
    }

    function sendClipboard(): void {
        const client = rfb.value;
        if (!client || typing.value || state.value !== 'connected') {
            return;
        }

        // noVNC 1.7 falls back to Latin-1 unless the server advertised
        // extended clipboard text and the Notify action.
        if (
            !client._clipboardServerCapabilitiesFormats?.[1] ||
            !client._clipboardServerCapabilitiesActions?.[1 << 27]
        ) {
            inputMessage.value =
                'The guest does not support the Unicode VNC clipboard.';
            return;
        }

        client.clipboardPasteFrom(pasteText.value);
        pasteText.value = '';
        inputMessage.value = 'Text sent. Paste it inside the guest.';
        markActive();
        client.focus();
    }

    function toggleFullscreen(): void {
        if (document.fullscreenElement) {
            // Refused (e.g. not allowed by the browser): nothing to do.
            document.exitFullscreen().catch(() => {});
        } else {
            container.value?.requestFullscreen().catch(() => {});
        }
    }

    const activityEvents = [
        'keydown',
        'mousedown',
        'mousemove',
        'wheel',
        'touchstart',
    ] as const;

    onMounted(() => {
        for (const event of activityEvents) {
            window.addEventListener(event, markActive, {
                capture: true,
                passive: true,
            });
        }

        // noVNC keeps the connection busy, so inactivity is measured here (ADR 0002).
        idleTimer = setInterval(() => {
            if (
                rfb.value &&
                Date.now() - lastActivity > props.idleMinutes * 60_000
            ) {
                state.value = 'idle';
                disconnect();
            }
        }, 30_000);

        void connect();
    });

    onBeforeUnmount(() => {
        unmounted = true;

        for (const event of activityEvents) {
            window.removeEventListener(event, markActive, { capture: true });
        }

        clearInterval(idleTimer);
        disconnect();
    });

    watch(
        () => props.console,
        () => void connect(),
    );
    return {
        branding,
        supportHref,
        supportTarget,
        screen,
        container,
        state,
        showPaste,
        pasteText,
        typing,
        keyboard,
        inputMessage,
        STATE_LABELS,
        reconnect,
        sendCtrlAltDel,
        typeText,
        sendClipboard,
        toggleFullscreen,
    };
}
