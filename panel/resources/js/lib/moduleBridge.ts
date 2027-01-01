const ALLOWED_METHODS = new Set(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
const ALLOWED_TOAST_TONES = new Set(['success', 'error', 'info', 'warning']);

const MAX_PATH_LENGTH = 1024;
const MAX_BODY_BYTES = 256 * 1024;
const MAX_ACTIVE_REQUESTS = 6;
const MAX_WAITING_REQUESTS = 100;
const MIN_HEIGHT = 200;
const MAX_HEIGHT = 20_000;
const MAX_TOAST_LENGTH = 300;

export type ToastTone = 'success' | 'error' | 'info' | 'warning';
export type ModuleMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export type ModuleAppearance = {
    dark: boolean;
    theme: Record<string, string>;
};

export type ModuleInit = ModuleAppearance & {
    page: {
        key: string;
        path: string;
        title: string;
        resource?: { type: 'server' | 'node'; uuid: string };
    };
    locale: string;
    user: { name: string; locale: string; act: boolean };
};

export type ModuleBridgeOptions = {
    frame: HTMLIFrameElement;
    api: string;
    base: string;
    init: ModuleInit | (() => ModuleInit);
    fetch?: typeof globalThis.fetch;
    navigate: (url: string) => void;
    toast: (tone: ToastTone, text: string) => void;
    resize: (height: number) => void;
    onReady?: () => void;
    onEntry?: (loaded: boolean) => void;
    reload?: () => void;
};

export type ModuleBridge = {
    appearance: (next?: ModuleAppearance) => void;
    dispose: () => void;
};

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isValidRequestId(value: unknown): value is number | string {
    if (typeof value === 'number') {
        return Number.isSafeInteger(value);
    }
    return typeof value === 'string' && value.length > 0 && value.length <= 64;
}

function currentOrigin(): string {
    return typeof window !== 'undefined' && window.location?.origin
        ? window.location.origin
        : 'http://localhost';
}

function readXsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
    if (!match) {
        return '';
    }
    try {
        return decodeURIComponent(match[1]);
    } catch {
        return '';
    }
}

function parseModulePath(
    path: unknown,
): { pathname: string; search: string } | null {
    if (typeof path !== 'string') {
        return null;
    }
    if (path.length === 0 || path.length > MAX_PATH_LENGTH) {
        return null;
    }
    if (!path.startsWith('/') || path.startsWith('//')) {
        return null;
    }
    if (
        path.includes('//') ||
        path.includes('..') ||
        path.includes('\\') ||
        path.includes('%') ||
        path.includes('#') ||
        /[\s\p{Cc}]/u.test(path)
    ) {
        return null;
    }

    const queryIndex = path.indexOf('?');
    const pathname = queryIndex === -1 ? path : path.slice(0, queryIndex);
    const search = queryIndex === -1 ? '' : path.slice(queryIndex);

    if (!/^\/[A-Za-z0-9_\-/]*$/.test(pathname)) {
        return null;
    }

    return { pathname, search };
}

function resolveApiUrl(api: string, path: unknown): string | null {
    const parsedPath = parseModulePath(path);
    const trimmedApi = api.replace(/\/+$/, '');
    if (!parsedPath || trimmedApi === '') {
        return null;
    }

    try {
        const origin = currentOrigin();
        const apiUrl = new URL(trimmedApi, origin);
        if (api.startsWith('/') && apiUrl.origin !== origin) {
            return null;
        }
        const prefix = `${apiUrl.pathname.replace(/\/+$/, '')}/`;
        const target = new URL(
            `${trimmedApi}${parsedPath.pathname}${parsedPath.search}`,
            apiUrl.origin,
        );
        if (
            target.origin !== apiUrl.origin ||
            !target.pathname.startsWith(prefix) ||
            target.username !== '' ||
            target.password !== '' ||
            target.hash !== ''
        ) {
            return null;
        }

        return api.startsWith('/')
            ? `${target.pathname}${target.search}`
            : target.toString();
    } catch {
        return null;
    }
}

function resolveNavigateUrl(base: string, path: unknown): string | null {
    const parsedPath = parseModulePath(path);
    const trimmedBase = base.replace(/\/+$/, '');
    if (!parsedPath || trimmedBase === '') {
        return null;
    }

    try {
        const origin = currentOrigin();
        const baseUrl = new URL(trimmedBase, origin);
        if (base.startsWith('/') && baseUrl.origin !== origin) {
            return null;
        }
        const basePath = baseUrl.pathname.replace(/\/+$/, '');
        const suffix = parsedPath.pathname === '/' ? '' : parsedPath.pathname;
        const target = new URL(
            `${trimmedBase}${suffix}${parsedPath.search}`,
            baseUrl.origin,
        );
        if (
            target.origin !== baseUrl.origin ||
            (target.pathname !== basePath &&
                !target.pathname.startsWith(`${basePath}/`)) ||
            target.pathname === `${basePath}/-` ||
            target.pathname.startsWith(`${basePath}/-/`) ||
            target.username !== '' ||
            target.password !== '' ||
            target.hash !== ''
        ) {
            return null;
        }

        return base.startsWith('/')
            ? `${target.pathname}${target.search}`
            : target.toString();
    } catch {
        return null;
    }
}

function serializeBody(
    method: string,
    body: unknown,
): { ok: true; value: string | undefined } | { ok: false; error: string } {
    if (body === undefined) {
        return { ok: true, value: undefined };
    }
    if (method === 'GET') {
        return { ok: false, error: 'GET requests cannot carry a body.' };
    }
    try {
        const serialized = JSON.stringify(body);
        if (typeof serialized !== 'string') {
            return { ok: false, error: 'The request body is not valid JSON.' };
        }
        const size = new TextEncoder().encode(serialized).byteLength;
        if (size > MAX_BODY_BYTES) {
            return { ok: false, error: 'The request body exceeds 256 KB.' };
        }
        return { ok: true, value: serialized };
    } catch {
        return { ok: false, error: 'The request body is not valid JSON.' };
    }
}

function sanitizeToastText(text: string): string {
    return text
        .slice(0, 4096)
        .replace(/(?![\t\n\r])\p{Cc}/gu, '')
        .trim()
        .slice(0, MAX_TOAST_LENGTH);
}

/**
 * Host-side bridge to a sandboxed module iframe (docs/adr/0115 §6).
 * Every message coming out of the frame is treated as hostile input.
 */
export function createModuleBridge(options: ModuleBridgeOptions): ModuleBridge {
    const fetchFn =
        options.fetch ??
        ((input: RequestInfo | URL, init?: RequestInit) =>
            globalThis.fetch(input, init));
    const reload = options.reload ?? (() => window.location.reload());
    const readInit = (): ModuleInit =>
        typeof options.init === 'function' ? options.init() : options.init;

    let appearanceOverride: ModuleAppearance | null = null;
    let activePort: MessagePort | null = null;
    let portAbort: AbortController | null = null;
    let handshaked = false;
    let disposed = false;
    let activeRequests = 0;
    const waitingQueue: Array<() => void> = [];

    function closeActivePort(): void {
        waitingQueue.length = 0;
        portAbort?.abort();
        portAbort = null;
        if (activePort !== null) {
            activePort.onmessage = null;
            activePort.close();
            activePort = null;
        }
    }

    function postToPort(port: MessagePort, payload: unknown): void {
        if (disposed || port !== activePort) {
            return;
        }
        port.postMessage(payload);
    }

    function drainQueue(): void {
        while (
            !disposed &&
            activeRequests < MAX_ACTIVE_REQUESTS &&
            waitingQueue.length > 0
        ) {
            const next = waitingQueue.shift();
            if (next) {
                activeRequests += 1;
                next();
            }
        }
    }

    async function executeRequest(
        port: MessagePort,
        signal: AbortSignal,
        id: number | string,
        method: string,
        url: string,
        body: string | undefined,
    ): Promise<void> {
        try {
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'X-XSRF-TOKEN': readXsrfToken(),
            };
            if (body !== undefined) {
                headers['Content-Type'] = 'application/json';
            }

            const response = await fetchFn(url, {
                method,
                credentials: 'same-origin',
                redirect: 'error',
                headers,
                ...(body !== undefined ? { body } : {}),
                signal,
            });

            if (disposed || port !== activePort) {
                return;
            }

            if (response.status === 401 || response.status === 419) {
                reload();
                postToPort(port, { id, error: 'Session expired.' });
                return;
            }

            let payload: unknown = null;
            try {
                payload = await response.json();
            } catch {
                payload = null;
            }

            if (response.status === 200) {
                if (
                    isRecord(payload) &&
                    typeof payload.status === 'number' &&
                    Number.isFinite(payload.status)
                ) {
                    postToPort(port, {
                        id,
                        status: payload.status,
                        data: 'data' in payload ? payload.data : null,
                    });
                } else {
                    postToPort(port, {
                        id,
                        error: 'The panel returned an invalid response.',
                    });
                }
                return;
            }

            const message =
                isRecord(payload) &&
                typeof payload.message === 'string' &&
                payload.message.trim() !== ''
                    ? payload.message.trim().slice(0, 1000)
                    : 'The request failed.';
            postToPort(port, { id, error: message });
        } catch {
            postToPort(port, { id, error: 'The request failed.' });
        } finally {
            activeRequests = Math.max(0, activeRequests - 1);
            drainQueue();
        }
    }

    function handleRequest(
        port: MessagePort,
        signal: AbortSignal,
        data: Record<string, unknown>,
    ): void {
        if (!isValidRequestId(data.id)) {
            return;
        }
        const id = data.id;

        if (
            typeof data.method !== 'string' ||
            !ALLOWED_METHODS.has(data.method)
        ) {
            postToPort(port, { id, error: 'Method is not allowed.' });
            return;
        }
        const method = data.method;

        const url = resolveApiUrl(options.api, data.path);
        if (url === null) {
            postToPort(port, { id, error: 'Path is not allowed.' });
            return;
        }

        const serialized = serializeBody(method, data.body);
        if (!serialized.ok) {
            postToPort(port, { id, error: serialized.error });
            return;
        }

        const run = () => {
            void executeRequest(
                port,
                signal,
                id,
                method,
                url,
                serialized.value,
            );
        };

        if (activeRequests < MAX_ACTIVE_REQUESTS) {
            activeRequests += 1;
            run();
            return;
        }

        if (waitingQueue.length >= MAX_WAITING_REQUESTS) {
            postToPort(port, { id, error: 'Too many requests are waiting.' });
            return;
        }

        waitingQueue.push(run);
    }

    function handlePortMessage(
        port: MessagePort,
        signal: AbortSignal,
        raw: unknown,
    ): void {
        if (
            disposed ||
            port !== activePort ||
            !isRecord(raw) ||
            typeof raw.type !== 'string'
        ) {
            return;
        }

        switch (raw.type) {
            case 'entry':
                if (typeof raw.loaded === 'boolean')
                    options.onEntry?.(raw.loaded);
                return;
            case 'request':
                handleRequest(port, signal, raw);
                return;
            case 'navigate': {
                const destination = resolveNavigateUrl(options.base, raw.path);
                if (destination !== null) {
                    options.navigate(destination);
                }
                return;
            }
            case 'resize': {
                if (
                    typeof raw.height === 'number' &&
                    Number.isFinite(raw.height) &&
                    raw.height >= 0
                ) {
                    const clamped = Math.min(
                        MAX_HEIGHT,
                        Math.max(MIN_HEIGHT, Math.ceil(raw.height)),
                    );
                    options.resize(clamped);
                }
                return;
            }
            case 'toast': {
                if (
                    typeof raw.tone === 'string' &&
                    ALLOWED_TOAST_TONES.has(raw.tone) &&
                    typeof raw.text === 'string'
                ) {
                    const text = sanitizeToastText(raw.text);
                    if (text !== '') {
                        options.toast(raw.tone as ToastTone, text);
                    }
                }
                return;
            }
            default:
                return;
        }
    }

    function buildHandshakeInit(): ModuleInit {
        const current = readInit();
        const appearance = appearanceOverride ?? {
            dark: current.dark,
            theme: current.theme,
        };
        return {
            page: { ...current.page },
            locale: current.locale,
            dark: Boolean(appearance.dark),
            theme: { ...appearance.theme },
            user: { ...current.user },
        };
    }

    function onWindowMessage(event: MessageEvent): void {
        if (disposed || handshaked) {
            return;
        }
        const contentWindow = options.frame.contentWindow;
        if (
            !contentWindow ||
            event.source !== contentWindow ||
            !isRecord(event.data) ||
            event.data.proxmotion !== 'module-ready'
        ) {
            return;
        }

        closeActivePort();
        const channel = new MessageChannel();
        const abortController = new AbortController();
        activePort = channel.port1;
        portAbort = abortController;
        handshaked = true;

        channel.port1.onmessage = (portEvent: MessageEvent) => {
            handlePortMessage(
                channel.port1,
                abortController.signal,
                portEvent.data,
            );
        };

        contentWindow.postMessage(
            {
                proxmotion: 'module-port',
                init: buildHandshakeInit(),
            },
            '*',
            [channel.port2],
        );
        options.onReady?.();
    }

    function onFrameLoad(): void {
        if (!disposed) {
            handshaked = false;
        }
    }

    window.addEventListener('message', onWindowMessage);
    options.frame.addEventListener('load', onFrameLoad);

    return {
        appearance(next?: ModuleAppearance): void {
            if (disposed) {
                return;
            }
            if (next !== undefined) {
                appearanceOverride = {
                    dark: Boolean(next.dark),
                    theme: { ...next.theme },
                };
            }
            const current = appearanceOverride ?? readInit();
            if (activePort !== null) {
                activePort.postMessage({
                    type: 'appearance',
                    dark: Boolean(current.dark),
                    theme: { ...current.theme },
                });
            }
        },
        dispose(): void {
            if (disposed) {
                return;
            }
            disposed = true;
            window.removeEventListener('message', onWindowMessage);
            options.frame.removeEventListener('load', onFrameLoad);
            closeActivePort();
        },
    };
}
