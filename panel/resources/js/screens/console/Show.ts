import type RFB from '@novnc/novnc';
import { computed, ref, shallowRef } from 'vue';
import {
    type ConsoleKeyboard,
    CONSOLE_KEYBOARDS,
    XK_ISO_LEVEL3_SHIFT,
    textToKeyPresses,
    XK_SHIFT_L,
} from '@/lib/keysyms';
import { useConsoleSession, type ConsoleProps } from './session';
export type Props = ConsoleProps<{
    url: string;
    password: string;
    expires_at: string;
}> & { keyboard?: ConsoleKeyboard };

export function useShow(props: Readonly<Props>) {
    const keyboard = ref<ConsoleKeyboard>(props.keyboard ?? 'us');
    const inputMessage = ref<string | null>(null);
    const rfb = shallowRef<RFB | null>(null);
    const showPaste = ref(false),
        pasteText = ref(''),
        typing = ref(false);
    let lastActivity = 0;
    const markActive = () => {
        lastActivity = Date.now();
    };
    const session = useConsoleSession(
        props,
        async ({ grant, screen, current, connected, end, cleanup }) => {
            const { default: Rfb } = await import('@novnc/novnc');
            if (!current()) return;
            const client = new Rfb(screen, grant.url, {
                credentials: { password: grant.password },
                wsProtocols: ['binary'],
            });
            rfb.value = client;
            const events = [
                'keydown',
                'mousedown',
                'mousemove',
                'wheel',
                'touchstart',
            ] as const;
            markActive();
            const idle = setInterval(() => {
                if (
                    current() &&
                    Date.now() - lastActivity >= props.idleMinutes * 60000
                )
                    end('idle');
            }, 30000);
            cleanup(() => {
                clearInterval(idle);
                for (const event of events)
                    window.removeEventListener(event, markActive, {
                        capture: true,
                    });
                rfb.value = null;
                inputMessage.value = null;
                keyboard.value = props.keyboard ?? 'us';
                showPaste.value = false;
                pasteText.value = '';
                typing.value = false;
                client.disconnect();
            });
            for (const event of events)
                window.addEventListener(event, markActive, {
                    capture: true,
                    passive: true,
                });
            client.scaleViewport = true;
            client.background = '#000';
            client.addEventListener('connect', () => {
                if (current()) {
                    connected();
                    client.focus();
                }
            });
            client.addEventListener('disconnect', () => end('disconnected'));
            client.addEventListener('credentialsrequired', () => {
                if (current())
                    client.sendCredentials({ password: grant.password });
            });
        },
    );
    const { state, branding } = session;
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

    function sendCtrlAltDel(): void {
        if (state.value !== 'connected') return;
        markActive();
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

            if (rfb.value !== client) return;
            pasteText.value = '';
            showPaste.value = false;
            markActive();
            client.focus();
        } finally {
            if (rfb.value === client) typing.value = false;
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

    return {
        ...session,
        supportHref,
        supportTarget,
        showPaste,
        pasteText,
        typing,
        keyboard,
        inputMessage,
        sendClipboard,
        keyboards: CONSOLE_KEYBOARDS,
        sendCtrlAltDel,
        typeText,
    };
}
