import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import source from '../../extensions/frame.js?raw';
import {
    createModuleBridge,
    type ModuleBridge,
    type ModuleInit,
} from './moduleBridge';

type FakeFrame = {
    element: HTMLIFrameElement;
    windowMock: { postMessage: ReturnType<typeof vi.fn> };
};

function makeFrame(): FakeFrame {
    const element = document.createElement('iframe');
    const windowMock = { postMessage: vi.fn() };
    Object.defineProperty(element, 'contentWindow', {
        value: windowMock,
        configurable: true,
    });
    return { element, windowMock };
}

function sampleInit(): ModuleInit {
    return {
        page: { key: 'overview', path: '/', title: 'Overview' },
        locale: 'en',
        dark: false,
        theme: { '--primary': '#112233', '--background': '#ffffff' },
        user: { name: 'Ada', locale: 'en', act: true },
    };
}

function dispatchHandshake(
    targetSource: unknown,
    data: unknown = { proxmotion: 'module-ready' },
): void {
    window.dispatchEvent(
        new MessageEvent('message', {
            data,
            source: targetSource as MessageEventSource,
        }),
    );
}

function nextPortMessage(port: MessagePort): Promise<unknown> {
    return new Promise((resolveMessage) => {
        port.addEventListener(
            'message',
            (event: MessageEvent) => resolveMessage(event.data),
            { once: true },
        );
        port.start();
    });
}

function tick(ms = 15): Promise<void> {
    return new Promise((resolveTimer) => setTimeout(resolveTimer, ms));
}

describe('createModuleBridge', () => {
    const bridges: ModuleBridge[] = [];

    beforeEach(() => {
        document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/';
    });

    afterEach(() => {
        while (bridges.length > 0) {
            bridges.pop()?.dispose();
        }
    });

    it('completes handshake once per document, drops foreign windows, and replaces old ports on reload', async () => {
        const { element, windowMock } = makeFrame();
        const onReady = vi.fn();
        const fetchMock = vi.fn().mockResolvedValue(
            new Response(JSON.stringify({ status: 200, data: { ok: true } }), {
                status: 200,
            }),
        );

        const bridge = createModuleBridge({
            frame: element,
            api: '/admin/modules/ups/-/api',
            base: '/admin/modules/ups',
            init: sampleInit(),
            fetch: fetchMock,
            navigate: vi.fn(),
            toast: vi.fn(),
            resize: vi.fn(),
            onReady,
        });
        bridges.push(bridge);

        // Foreign source window is ignored.
        dispatchHandshake({ postMessage: vi.fn() });
        // Unknown message from the frame window is ignored.
        dispatchHandshake(windowMock, { proxmotion: 'other' });
        expect(windowMock.postMessage).not.toHaveBeenCalled();
        expect(onReady).not.toHaveBeenCalled();

        // First handshake succeeds.
        dispatchHandshake(windowMock);
        expect(onReady).toHaveBeenCalledTimes(1);
        expect(windowMock.postMessage).toHaveBeenCalledTimes(1);
        const [firstPayload, firstOrigin, firstTransfer] =
            windowMock.postMessage.mock.calls[0];
        expect(firstPayload).toEqual({
            proxmotion: 'module-port',
            init: sampleInit(),
        });
        expect(firstOrigin).toBe('*');
        const firstPort = firstTransfer[0] as MessagePort;
        expect(typeof firstPort.postMessage).toBe('function');

        // A second handshake from the same document is dropped.
        dispatchHandshake(windowMock);
        expect(onReady).toHaveBeenCalledTimes(1);
        expect(windowMock.postMessage).toHaveBeenCalledTimes(1);

        // After the iframe loads a new document, a new handshake replaces and closes the old port.
        element.dispatchEvent(new Event('load'));
        dispatchHandshake(windowMock);
        expect(onReady).toHaveBeenCalledTimes(2);
        expect(windowMock.postMessage).toHaveBeenCalledTimes(2);
        const secondPort = windowMock.postMessage.mock
            .calls[1][2][0] as MessagePort;
        expect(secondPort === firstPort).toBe(false);

        // Messages sent on the old closed port are ignored.
        firstPort.postMessage({
            id: 1,
            type: 'request',
            method: 'GET',
            path: '/items',
        });
        await tick();
        expect(fetchMock).not.toHaveBeenCalled();

        // Messages sent on the new port work.
        const replyPromise = nextPortMessage(secondPort);
        secondPort.postMessage({
            id: 2,
            type: 'request',
            method: 'GET',
            path: '/items',
        });
        expect(await replyPromise).toEqual({
            id: 2,
            status: 200,
            data: { ok: true },
        });
    });

    it('rejects hostile request and navigation paths', async () => {
        const { element, windowMock } = makeFrame();
        const fetchMock = vi.fn();
        const navigate = vi.fn();

        const bridge = createModuleBridge({
            frame: element,
            api: '/admin/modules/ups/-/api',
            base: '/admin/modules/ups',
            init: sampleInit(),
            fetch: fetchMock,
            navigate,
            toast: vi.fn(),
            resize: vi.fn(),
        });
        bridges.push(bridge);

        dispatchHandshake(windowMock);
        const port = windowMock.postMessage.mock.calls[0][2][0] as MessagePort;

        const invalidPaths = [
            '',
            'reports',
            '//evil.example/steal',
            '/reports//1',
            '/../frame/overview',
            '/reports/..',
            '/reports\\1',
            '/reports%2f1',
            '/reports?filter=%2e%2e',
            'https://evil.example/reports',
            'javascript:alert(1)',
            '/reports#section',
            '/reports/with space',
            `/${'a'.repeat(1024)}`,
        ];

        let id = 1;
        for (const badPath of invalidPaths) {
            const currentId = id++;
            const reply = nextPortMessage(port);
            port.postMessage({
                id: currentId,
                type: 'request',
                method: 'GET',
                path: badPath,
            });
            expect(await reply).toEqual({
                id: currentId,
                error: 'Path is not allowed.',
            });

            port.postMessage({
                type: 'navigate',
                path: badPath,
            });
        }

        // Navigating into the reserved /-/ space is also refused.
        port.postMessage({ type: 'navigate', path: '/-/api/notes' });
        port.postMessage({ type: 'navigate', path: '/-' });
        await tick();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(navigate).not.toHaveBeenCalled();

        // Valid paths up to 1024 characters and valid module navigations pass.
        fetchMock.mockResolvedValue(
            new Response(JSON.stringify({ status: 200, data: 'ok' }), {
                status: 200,
            }),
        );
        const maxValidPath = `/${'a'.repeat(1023)}`;
        const okReply = nextPortMessage(port);
        port.postMessage({
            id: 999,
            type: 'request',
            method: 'GET',
            path: maxValidPath,
        });
        expect(await okReply).toEqual({ id: 999, status: 200, data: 'ok' });
        expect(fetchMock).toHaveBeenCalledWith(
            `/admin/modules/ups/-/api${maxValidPath}`,
            expect.objectContaining({ method: 'GET' }),
        );

        port.postMessage({ type: 'navigate', path: '/' });
        port.postMessage({ type: 'navigate', path: '/reports/monthly?page=2' });
        await tick();
        expect(navigate).toHaveBeenNthCalledWith(1, '/admin/modules/ups');
        expect(navigate).toHaveBeenNthCalledWith(
            2,
            '/admin/modules/ups/reports/monthly?page=2',
        );
    });

    it('enforces allowed methods, 256 KB JSON bodies, XSRF headers, error sanitization, and 401/419 reloads', async () => {
        document.cookie = 'XSRF-TOKEN=token%2B123; path=/';
        const { element, windowMock } = makeFrame();
        const reload = vi.fn();
        const fetchMock = vi.fn();

        const bridge = createModuleBridge({
            frame: element,
            api: '/admin/modules/ups/-/api',
            base: '/admin/modules/ups',
            init: sampleInit(),
            fetch: fetchMock,
            navigate: vi.fn(),
            toast: vi.fn(),
            resize: vi.fn(),
            reload,
        });
        bridges.push(bridge);

        dispatchHandshake(windowMock);
        const port = windowMock.postMessage.mock.calls[0][2][0] as MessagePort;

        // Disallowed verb.
        let reply = nextPortMessage(port);
        port.postMessage({
            id: 1,
            type: 'request',
            method: 'HEAD',
            path: '/notes',
        });
        expect(await reply).toEqual({
            id: 1,
            error: 'Method is not allowed.',
        });

        // GET with body is refused.
        reply = nextPortMessage(port);
        port.postMessage({
            id: 2,
            type: 'request',
            method: 'GET',
            path: '/notes',
            body: { nope: true },
        });
        expect(await reply).toEqual({
            id: 2,
            error: 'GET requests cannot carry a body.',
        });

        // Oversized body (> 256 KB) is refused before fetch.
        reply = nextPortMessage(port);
        port.postMessage({
            id: 3,
            type: 'request',
            method: 'POST',
            path: '/notes',
            body: { text: 'x'.repeat(256 * 1024) },
        });
        expect(await reply).toEqual({
            id: 3,
            error: 'The request body exceeds 256 KB.',
        });
        expect(fetchMock).not.toHaveBeenCalled();

        // Valid POST carries X-XSRF-TOKEN, credentials, redirect: 'error', and strips response headers.
        fetchMock.mockResolvedValueOnce(
            new Response(
                JSON.stringify({ status: 201, data: { saved: true } }),
                {
                    status: 200,
                    headers: { 'X-Secret-Header': 'never-exposed' },
                },
            ),
        );
        reply = nextPortMessage(port);
        port.postMessage({
            id: 4,
            type: 'request',
            method: 'POST',
            path: '/notes?draft=1',
            body: { title: 'Hello' },
        });
        const postResult = await reply;
        expect(postResult).toEqual({
            id: 4,
            status: 201,
            data: { saved: true },
        });
        expect(Object.keys(postResult as object)).toEqual([
            'id',
            'status',
            'data',
        ]);
        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/modules/ups/-/api/notes?draft=1',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'error',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': 'token+123',
                },
                body: JSON.stringify({ title: 'Hello' }),
            }),
        );

        // Panel refusal (e.g. 403 / 502) forwards plain message text only.
        fetchMock.mockResolvedValueOnce(
            new Response(JSON.stringify({ message: 'Module crashed.' }), {
                status: 502,
                headers: { 'Set-Cookie': 'secret=1' },
            }),
        );
        reply = nextPortMessage(port);
        port.postMessage({
            id: 5,
            type: 'request',
            method: 'DELETE',
            path: '/notes/1',
        });
        expect(await reply).toEqual({ id: 5, error: 'Module crashed.' });

        // 401 and 419 reload the panel page.
        for (const [reqId, status] of [
            [6, 401],
            [7, 419],
        ] as const) {
            fetchMock.mockResolvedValueOnce(new Response('', { status }));
            reply = nextPortMessage(port);
            port.postMessage({
                id: reqId,
                type: 'request',
                method: 'PUT',
                path: '/notes/1',
                body: {},
            });
            expect(await reply).toEqual({
                id: reqId,
                error: 'Session expired.',
            });
        }
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('limits concurrency to 6 active requests and 100 waiting requests', async () => {
        const { element, windowMock } = makeFrame();
        const resolvers: Array<() => void> = [];
        const fetchMock = vi.fn().mockImplementation(
            () =>
                new Promise<Response>((resolveFetch) => {
                    resolvers.push(() =>
                        resolveFetch(
                            new Response(
                                JSON.stringify({ status: 200, data: null }),
                                { status: 200 },
                            ),
                        ),
                    );
                }),
        );

        const bridge = createModuleBridge({
            frame: element,
            api: '/admin/modules/ups/-/api',
            base: '/admin/modules/ups',
            init: sampleInit(),
            fetch: fetchMock,
            navigate: vi.fn(),
            toast: vi.fn(),
            resize: vi.fn(),
        });
        bridges.push(bridge);

        dispatchHandshake(windowMock);
        const port = windowMock.postMessage.mock.calls[0][2][0] as MessagePort;

        const messages: Array<Record<string, unknown>> = [];
        port.onmessage = (event: MessageEvent) => {
            messages.push(event.data as Record<string, unknown>);
        };

        // Send 6 active + 100 queued + 1 overflow = 107 requests.
        for (let id = 1; id <= 107; id += 1) {
            port.postMessage({
                id,
                type: 'request',
                method: 'PATCH',
                path: '/items',
                body: { id },
            });
        }
        await tick(25);

        expect(fetchMock).toHaveBeenCalledTimes(6);
        expect(messages).toEqual([
            { id: 107, error: 'Too many requests are waiting.' },
        ]);

        // Completing 2 active requests starts 2 queued requests.
        resolvers.shift()?.();
        resolvers.shift()?.();
        await tick(25);
        expect(fetchMock).toHaveBeenCalledTimes(8);

        // Drain the rest.
        while (resolvers.length > 0) {
            const batch = resolvers.splice(0, resolvers.length);
            for (const finish of batch) {
                finish();
            }
            await tick(15);
        }
        expect(fetchMock).toHaveBeenCalledTimes(106);
        expect(messages).toHaveLength(107);
    });

    it('clamps resize heights, validates text-only toasts, syncs appearance, and disposes cleanly', async () => {
        const { element, windowMock } = makeFrame();
        const resize = vi.fn();
        const toast = vi.fn();

        const bridge = createModuleBridge({
            frame: element,
            api: '/admin/modules/ups/-/api',
            base: '/admin/modules/ups',
            init: sampleInit(),
            fetch: vi.fn(),
            navigate: vi.fn(),
            toast,
            resize,
        });
        bridges.push(bridge);

        dispatchHandshake(windowMock);
        const port = windowMock.postMessage.mock.calls[0][2][0] as MessagePort;

        port.postMessage({ type: 'resize', height: 50 });
        port.postMessage({ type: 'resize', height: 480.2 });
        port.postMessage({ type: 'resize', height: 99_999 });
        port.postMessage({ type: 'resize', height: -10 });
        port.postMessage({ type: 'resize', height: Number.NaN });
        port.postMessage({ type: 'resize', height: '500' });

        port.postMessage({
            type: 'toast',
            tone: 'success',
            text: '  <b>Saved</b>\u0000  ',
        });
        port.postMessage({
            type: 'toast',
            tone: 'warning',
            text: 'w'.repeat(450),
        });
        port.postMessage({ type: 'toast', tone: 'danger', text: 'bad tone' });
        port.postMessage({ type: 'toast', tone: 'info', text: '   ' });
        port.postMessage({ type: 'unknown', anything: true });
        await tick();

        expect(resize.mock.calls).toEqual([[200], [481], [20_000]]);
        expect(toast).toHaveBeenCalledTimes(2);
        expect(toast).toHaveBeenNthCalledWith(1, 'success', '<b>Saved</b>');
        expect(toast).toHaveBeenNthCalledWith(2, 'warning', 'w'.repeat(300));

        const appearanceUpdate = nextPortMessage(port);
        bridge.appearance({
            dark: true,
            theme: { '--primary': '#abcdef' },
        });
        expect(await appearanceUpdate).toEqual({
            type: 'appearance',
            dark: true,
            theme: { '--primary': '#abcdef' },
        });

        bridge.dispose();
        port.postMessage({ type: 'resize', height: 600 });
        await tick();
        expect(resize).toHaveBeenCalledTimes(3);
    });

    it('ships a self-contained frame.js under 8 KB with a frozen, non-writable window.proxmotion', async () => {
        expect(source.length).toBeLessThan(8192);
        expect(source).not.toMatch(/\b(?:import|export)\b/);

        const parentMock = { postMessage: vi.fn() };
        const listeners = new Map<string, Set<(event: Event) => void>>();
        const docEl = document.createElement('html');
        const bodyEl = document.createElement('body');
        const appEl = document.createElement('div');
        appEl.id = 'app';
        Object.defineProperty(appEl, 'scrollHeight', { value: 340 });
        bodyEl.appendChild(appEl);
        docEl.appendChild(bodyEl);

        const fakeWindow: Record<string, unknown> = {
            parent: parentMock,
            document: {
                addEventListener(type: string, fn: (event: Event) => void) {
                    if (!listeners.has(type)) listeners.set(type, new Set());
                    listeners.get(type)?.add(fn);
                },
                documentElement: docEl,
                body: bodyEl,
                getElementById: (id: string) => (id === 'app' ? appEl : null),
            },
            ResizeObserver: class {
                observe = vi.fn();
            },
            addEventListener(type: string, fn: (event: Event) => void) {
                if (!listeners.has(type)) listeners.set(type, new Set());
                listeners.get(type)?.add(fn);
            },
            removeEventListener(type: string, fn: (event: Event) => void) {
                listeners.get(type)?.delete(fn);
            },
        };

        // oxlint-disable-next-line typescript/no-implied-eval -- the panel's own file, run as the frame runs it
        new Function('window', 'document', 'ResizeObserver', source)(
            fakeWindow,
            fakeWindow.document,
            fakeWindow.ResizeObserver,
        );

        expect(parentMock.postMessage).toHaveBeenCalledWith(
            { proxmotion: 'module-ready' },
            '*',
        );
        const descriptor = Object.getOwnPropertyDescriptor(
            fakeWindow,
            'proxmotion',
        );
        expect(descriptor?.writable).toBe(false);
        expect(descriptor?.configurable).toBe(false);
        const api = fakeWindow.proxmotion as {
            ready: Promise<ModuleInit>;
            request: (
                method: string,
                path: string,
                body?: unknown,
            ) => Promise<{ status: number; data: unknown }>;
            navigate: (path: string) => void;
            resize: (height: number) => void;
            toast: (tone: string, text: string) => void;
        };
        expect(Object.isFrozen(api)).toBe(true);

        const channel = new MessageChannel();
        // Foreign handshake source is ignored by frame.js.
        for (const fn of listeners.get('message') ?? []) {
            fn(
                new MessageEvent('message', {
                    source: {} as MessageEventSource,
                    data: { proxmotion: 'module-port', init: sampleInit() },
                    ports: [channel.port2],
                }),
            );
        }
        expect(docEl.lang).toBe('');

        // Parent handshake is accepted once and applies lang, dark, and CSS variables.
        for (const fn of listeners.get('message') ?? []) {
            fn(
                new MessageEvent('message', {
                    source: parentMock as unknown as MessageEventSource,
                    data: {
                        proxmotion: 'module-port',
                        init: {
                            ...sampleInit(),
                            locale: 'tr',
                            dark: true,
                        },
                    },
                    ports: [channel.port2],
                }),
            );
        }
        expect(listeners.get('message')?.size ?? 0).toBe(0);

        const readyValue = await api.ready;
        expect(readyValue.locale).toBe('tr');
        expect(readyValue.dark).toBe(true);
        expect(docEl.lang).toBe('tr');
        expect(docEl.classList.contains('dark')).toBe(true);
        expect(docEl.style.getPropertyValue('--primary')).toBe('#112233');

        const received: unknown[] = [];
        channel.port1.onmessage = (event: MessageEvent) => {
            const payload = event.data as Record<string, unknown>;
            received.push(payload);
            if (payload.type === 'request') {
                channel.port1.postMessage({
                    id: payload.id,
                    status: 200,
                    data: { items: [1, 2] },
                });
            }
        };

        for (const fn of listeners.get('error') ?? []) {
            const event = new Event('error');
            Object.defineProperty(event, 'target', {
                value: { id: 'module-entry' },
            });
            fn(event);
        }
        await tick();
        expect(received).toContainEqual({ type: 'entry', loaded: false });
        const response = await api.request('get', '/items');
        expect(response).toEqual({ status: 200, data: { items: [1, 2] } });

        channel.port1.postMessage({
            type: 'appearance',
            dark: false,
            theme: { '--background': '#fafafa' },
        });
        await tick();
        expect(docEl.classList.contains('dark')).toBe(false);
        expect(docEl.style.getPropertyValue('--primary')).toBe('');
        expect(docEl.style.getPropertyValue('--background')).toBe('#fafafa');

        expect(received).toContainEqual({ type: 'resize', height: 340 });
        channel.port1.close();
        channel.port2.close();
    });
});
