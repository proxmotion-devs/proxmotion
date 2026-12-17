import type RFB from '@novnc/novnc';
import { computed, ref, shallowRef } from 'vue';
import { textToKeyPresses, XK_SHIFT_L } from '@/lib/keysyms';
import { useConsoleSession, type ConsoleProps } from './session';
export type Props = ConsoleProps<{
    url: string;
    password: string;
    expires_at: string;
}>;

export function useShow(props: Readonly<Props>) {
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

        if (!client || typing.value) {
            return;
        }

        typing.value = true;

        try {
            for (const { keysym, shift } of textToKeyPresses(pasteText.value)) {
                if (rfb.value !== client || state.value !== 'connected') {
                    return;
                }

                if (shift) {
                    client.sendKey(XK_SHIFT_L, 'ShiftLeft', true);
                }

                client.sendKey(keysym, null, true);
                client.sendKey(keysym, null, false);

                if (shift) {
                    client.sendKey(XK_SHIFT_L, 'ShiftLeft', false);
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

    return {
        ...session,
        supportHref,
        supportTarget,
        showPaste,
        pasteText,
        typing,
        sendCtrlAltDel,
        typeText,
    };
}
