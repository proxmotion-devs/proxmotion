(function () {
    'use strict';

    const root = document.documentElement;
    const host = window.parent;
    const appliedVariables = new Set();
    const pending = new Map();
    let port = null;
    let nextId = 1;
    let lastHeight = 0;
    let resolveReady;

    const ready = new Promise((resolve) => {
        resolveReady = resolve;
    });

    function applyAppearance(locale, dark, theme) {
        if (typeof locale === 'string' && locale !== '') {
            root.lang = locale;
        }
        root.classList.toggle('dark', Boolean(dark));
        // Form fields and scroll bars follow.
        root.style.colorScheme = dark ? 'dark' : 'light';

        const variables =
            theme !== null && typeof theme === 'object' ? theme : {};
        for (const name of appliedVariables) {
            if (!Object.hasOwn(variables, name)) {
                root.style.removeProperty(name);
                appliedVariables.delete(name);
            }
        }
        for (const [name, value] of Object.entries(variables)) {
            if (!name.startsWith('--') || typeof value !== 'string') {
                continue;
            }
            if (value === '') {
                root.style.removeProperty(name);
                appliedVariables.delete(name);
            } else {
                root.style.setProperty(name, value);
                appliedVariables.add(name);
            }
        }
    }

    function send(message) {
        if (port !== null) {
            port.postMessage(message);
            return;
        }
        void ready.then(() => {
            port.postMessage(message);
        });
    }

    function measureHeight() {
        const app = document.getElementById('app');
        const body = document.body;
        const height = Math.ceil(
            Math.max(
                app ? app.scrollHeight : 0,
                body ? body.offsetHeight : 0,
                root ? root.offsetHeight : 0,
            ),
        );
        if (height > 0 && height !== lastHeight) {
            lastHeight = height;
            send({ type: 'resize', height });
        }
    }

    function observeHeight() {
        if (typeof ResizeObserver === 'function') {
            const observer = new ResizeObserver(measureHeight);
            if (root) observer.observe(root);
            if (document.body) observer.observe(document.body);
            const app = document.getElementById('app');
            if (app) observer.observe(app);
        }
        window.addEventListener('load', measureHeight);
        measureHeight();
    }

    function onPortMessage(event) {
        const data = event.data;
        if (data === null || typeof data !== 'object') {
            return;
        }
        if (data.type === 'appearance') {
            applyAppearance(undefined, data.dark, data.theme);
            return;
        }
        if (
            (typeof data.id === 'number' || typeof data.id === 'string') &&
            pending.has(data.id)
        ) {
            const entry = pending.get(data.id);
            pending.delete(data.id);
            if (typeof data.error === 'string') {
                entry.reject(new Error(data.error));
            } else {
                entry.resolve({ status: data.status, data: data.data });
            }
        }
    }

    function onHandshake(event) {
        if (
            port !== null ||
            event.source !== host ||
            event.data === null ||
            typeof event.data !== 'object' ||
            event.data.proxmotion !== 'module-port' ||
            !event.ports ||
            !event.ports[0]
        ) {
            return;
        }

        port = event.ports[0];
        window.removeEventListener('message', onHandshake);
        port.onmessage = onPortMessage;

        const raw =
            event.data.init !== null && typeof event.data.init === 'object'
                ? event.data.init
                : {};
        applyAppearance(raw.locale, raw.dark, raw.theme);

        resolveReady(
            Object.freeze({
                page: raw.page,
                locale: raw.locale,
                dark: Boolean(raw.dark),
                theme:
                    raw.theme !== null && typeof raw.theme === 'object'
                        ? Object.freeze({ ...raw.theme })
                        : Object.freeze({}),
                user: raw.user,
            }),
        );
        observeHeight();
    }

    function request(method, path, body) {
        const verb = typeof method === 'string' ? method.toUpperCase() : method;
        return ready.then(
            () =>
                new Promise((resolve, reject) => {
                    const id = nextId++;
                    pending.set(id, { resolve, reject });
                    try {
                        const message = {
                            id,
                            type: 'request',
                            method: verb,
                            path,
                        };
                        if (body !== undefined) {
                            message.body = body;
                        }
                        port.postMessage(message);
                    } catch (error) {
                        pending.delete(id);
                        reject(error);
                    }
                }),
        );
    }

    function navigate(path) {
        send({ type: 'navigate', path });
    }

    function resize(height) {
        const numeric = Number(height);
        if (!Number.isFinite(numeric)) {
            return;
        }
        const rounded = Math.ceil(numeric);
        lastHeight = rounded;
        send({ type: 'resize', height: rounded });
    }

    function toast(tone, text) {
        send({ type: 'toast', tone, text });
    }

    Object.defineProperty(window, 'proxmotion', {
        value: Object.freeze({
            ready,
            request,
            navigate,
            resize,
            toast,
        }),
        writable: false,
        configurable: false,
        enumerable: true,
    });

    // The module can await the bridge before its entry script finishes loading.
    function entry(event) {
        if (event.target?.id === 'module-entry') {
            send({ type: 'entry', loaded: event.type === 'load' });
        }
    }
    document.addEventListener('load', entry, true);
    document.addEventListener('error', entry, true);
    window.addEventListener('message', onHandshake);
    host.postMessage({ proxmotion: 'module-ready' }, '*');
})();
