import { ref } from 'vue';
import { useConsoleSession, type ConsoleProps } from './session';
export type Props = ConsoleProps & { backUrl: string; recovery?: boolean };

export function useTerminal(props: Readonly<Props>) {
    const terminalFailure = ref(false);
    const session = useConsoleSession(
        props,
        async ({ screen, grant, current, connected, end, cleanup }) => {
            terminalFailure.value = false;
            const [{ Terminal }, { FitAddon }] = await Promise.all([
                import('@xterm/xterm'),
                import('@xterm/addon-fit'),
                import('@xterm/xterm/css/xterm.css'),
            ]);
            if (!current()) return;
            const encoder = new TextEncoder();
            const client = new WebSocket(grant.url, 'binary');
            let refresh: ReturnType<typeof setInterval> | undefined;
            let observer: ResizeObserver | undefined;
            let terminal: InstanceType<typeof Terminal> | undefined;
            cleanup(() => {
                clearInterval(refresh);
                observer?.disconnect();
                client.close();
                terminal?.dispose();
            });
            client.binaryType = 'arraybuffer';
            const display = new Terminal({
                cursorBlink: true,
                scrollback: 2000,
            });
            terminal = display;
            const fit = new FitAddon();
            display.loadAddon(fit);
            display.open(screen);
            let lastInput = Date.now();

            const resize = () => {
                if (current() && client.readyState === WebSocket.OPEN) {
                    client.send(`1:${display.cols}:${display.rows}:`);
                }
            };
            display.onResize(resize);
            observer = new ResizeObserver(() => {
                if (current()) fit.fit();
            });
            observer.observe(screen);
            display.onData((input) => {
                if (current() && client.readyState === WebSocket.OPEN) {
                    lastInput = Date.now();
                    client.send(`0:${encoder.encode(input).length}:${input}`);
                }
            });

            client.onopen = () => {
                if (!current()) return;
                connected();
                lastInput = Date.now();
                fit.fit();
                resize();
                display.focus();
                refresh = setInterval(() => {
                    if (Date.now() - lastInput >= props.idleMinutes * 60_000) {
                        end('idle');
                    } else if (
                        current() &&
                        client.readyState === WebSocket.OPEN
                    ) {
                        client.send('2');
                    }
                }, 15_000);
            };
            client.onmessage = ({
                data,
            }: MessageEvent<ArrayBuffer | string>) => {
                if (current()) {
                    display.write(
                        typeof data === 'string' ? data : new Uint8Array(data),
                    );
                }
            };

            client.onclose = ({ code }) => {
                if (!current()) return;
                terminalFailure.value =
                    code === 4003 || session.state.value === 'connecting';
                end(terminalFailure.value ? 'failed' : 'disconnected');
            };
        },
    );
    return { ...session, terminalFailure };
}
