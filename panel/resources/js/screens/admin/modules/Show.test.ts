import { effectScope, nextTick, reactive, ref } from 'vue';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useModulePage, type Props } from './Show';

const { visit, setLayoutProps, pageProps, resolvedAppearance, sonner } =
    vi.hoisted(() => ({
        visit: vi.fn(),
        setLayoutProps: vi.fn(),
        pageProps: {
            auth: { user: { permissions: ['extensions.view'] } },
            themeSettings: { css: '' },
            branding: { color: null as string | null },
        },
        resolvedAppearance: { value: 'light' as 'light' | 'dark' },
        sonner: {
            success: vi.fn(),
            error: vi.fn(),
            info: vi.fn(),
            warning: vi.fn(),
        },
    }));

vi.mock('@inertiajs/vue3', () => ({
    router: { visit },
    setLayoutProps,
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/composables/useAppearance', async () => {
    const { computed } = await import('vue');
    return {
        useAppearance: () => ({
            resolvedAppearance: computed(() => resolvedAppearance.value),
        }),
    };
});

vi.mock('vue-sonner', () => ({
    toast: sonner,
}));

function makeFrame() {
    const iframe = document.createElement('iframe');
    const contentWindow = { postMessage: vi.fn() };
    Object.defineProperty(iframe, 'contentWindow', {
        value: contentWindow,
        configurable: true,
    });
    return { iframe, contentWindow };
}

function makeProps(overrides: Partial<Props> = {}): Props {
    return {
        module: {
            key: 'ups',
            name: 'UPS Monitor',
            version: '1.2.0',
            publisher: 'Acme Corp',
        },
        page: {
            key: 'reports',
            path: '/reports',
            title: 'Monthly reports',
        },
        pages: [
            {
                key: 'overview',
                path: '/',
                title: 'Overview',
                href: '/admin/modules/ups',
                current: false,
            },
            {
                key: 'reports',
                path: '/reports',
                title: 'Monthly reports',
                href: '/admin/modules/ups/reports',
                current: true,
            },
        ],
        frame: '/admin/modules/ups/-/frame/reports',
        base: '/admin/modules/ups',
        api: '/admin/modules/ups/-/api',
        user: { name: 'Ada', locale: 'tr', act: true },
        ...overrides,
    };
}

function handshake(contentWindow: unknown): MessagePort {
    window.dispatchEvent(
        new MessageEvent('message', {
            data: { proxmotion: 'module-ready' },
            source: contentWindow as MessageEventSource,
        }),
    );
    const calls = (contentWindow as { postMessage: ReturnType<typeof vi.fn> })
        .postMessage.mock.calls;
    const latest = calls.at(-1);
    return latest?.[2]?.[0] as MessagePort;
}

beforeEach(() => {
    vi.useFakeTimers();
    visit.mockReset();
    pageProps.auth.user.permissions = ['extensions.view'];
    setLayoutProps.mockReset();
    sonner.success.mockReset();
    sonner.error.mockReset();
    sonner.info.mockReset();
    sonner.warning.mockReset();
    resolvedAppearance.value = 'light';
    document.documentElement.classList.remove('dark');
    document.documentElement.removeAttribute('style');
});

afterEach(() => {
    vi.useRealTimers();
});

it('sets literal breadcrumbs for the module and page under Extensions', () => {
    const scope = effectScope();
    const { iframe } = makeFrame();
    scope.run(() => {
        useModulePage(makeProps(), ref(iframe));
    });

    expect(setLayoutProps).toHaveBeenCalledWith({
        breadcrumbs: [
            {
                title: 'Extensions',
                href: expect.objectContaining({ url: '/admin/extensions' }),
            },
            {
                title: 'UPS Monitor',
                href: { url: '/admin/modules/ups', method: 'get' },
                literal: true,
            },
            {
                title: 'Monthly reports',
                href: { url: '/admin/modules/ups/reports', method: 'get' },
                literal: true,
            },
        ],
    });
    scope.stop();
});

it('links only to accessible pages when the module has no root page', () => {
    pageProps.auth.user.permissions = ['modules.use'];
    const scope = effectScope();
    const { iframe } = makeFrame();
    scope.run(() => useModulePage(makeProps({ pages: [] }), ref(iframe)));
    expect(
        setLayoutProps.mock.calls[0][0].breadcrumbs.map(
            (item: { href: { url: string } }) => item.href.url,
        ),
    ).toEqual(['/admin/modules/ups/reports', '/admin/modules/ups/reports']);
    scope.stop();
});

it('offers a retry when the entry script fails after the handshake', async () => {
    vi.useRealTimers();
    const scope = effectScope();
    const { iframe, contentWindow } = makeFrame();
    const page = scope.run(() => useModulePage(makeProps(), ref(iframe)))!;
    const port = handshake(contentWindow);
    expect(page.state.value).toBe('loading');
    port.postMessage({ type: 'entry', loaded: false });
    await vi.waitFor(() => expect(page.state.value).toBe('failed'));
    page.loadAgain();
    await nextTick();
    expect(page.state.value).toBe('loading');
    scope.stop();
});

it('transitions from loading to failed after 15 s and reloads on loadAgain', async () => {
    const scope = effectScope();
    const { iframe, contentWindow } = makeFrame();
    let page!: ReturnType<typeof useModulePage>;

    scope.run(() => {
        page = useModulePage(makeProps(), ref(iframe));
    });

    expect(page.state.value).toBe('loading');
    vi.advanceTimersByTime(14_999);
    expect(page.state.value).toBe('loading');
    vi.advanceTimersByTime(1);
    expect(page.state.value).toBe('failed');

    // Late handshake after failure does not revive the timed-out bridge.
    window.dispatchEvent(
        new MessageEvent('message', {
            data: { proxmotion: 'module-ready' },
            source: contentWindow as unknown as MessageEventSource,
        }),
    );
    expect(page.state.value).toBe('failed');

    // Load again starts a fresh handshake attempt.
    page.loadAgain();
    await nextTick();
    expect(page.state.value).toBe('loading');
    expect(page.attempt.value).toBe(1);
    expect(iframe.src).toContain('/admin/modules/ups/-/frame/reports');

    handshake(contentWindow).postMessage({ type: 'entry', loaded: true });
    await vi.waitFor(() => expect(page.state.value).toBe('ready'));

    // Advancing past 15 s once ready stays ready.
    vi.advanceTimersByTime(20_000);
    expect(page.state.value).toBe('ready');
    scope.stop();
});

it('navigates only below props.base, updates height, forwards toasts, and syncs theme changes', async () => {
    vi.useRealTimers();
    const scope = effectScope();
    const { iframe, contentWindow } = makeFrame();
    const props = reactive(makeProps());
    document.documentElement.style.setProperty('--primary', '#102030');

    let page!: ReturnType<typeof useModulePage>;
    scope.run(() => {
        page = useModulePage(props, ref(iframe));
    });

    const port = handshake(contentWindow);
    port.postMessage({ type: 'entry', loaded: true });
    await vi.waitFor(() => expect(page.state.value).toBe('ready'));
    expect(contentWindow.postMessage.mock.calls[0][0].init).toMatchObject({
        locale: 'tr',
        dark: false,
        theme: expect.objectContaining({ '--primary': '#102030' }),
    });

    const messages: unknown[] = [];
    port.onmessage = (event: MessageEvent) => {
        messages.push(event.data);
    };

    port.postMessage({ type: 'navigate', path: '/' });
    port.postMessage({ type: 'navigate', path: '/details?id=5' });
    port.postMessage({ type: 'navigate', path: '/-/api/secret' });
    port.postMessage({ type: 'navigate', path: '/../other' });
    port.postMessage({ type: 'resize', height: 620 });
    port.postMessage({ type: 'toast', tone: 'info', text: 'Refreshed' });

    await new Promise((resolveTimer) => setTimeout(resolveTimer, 20));
    expect(visit.mock.calls).toEqual([
        ['/admin/modules/ups'],
        ['/admin/modules/ups/details?id=5'],
    ]);
    expect(page.height.value).toBe(620);
    expect(sonner.info).toHaveBeenCalledWith('Refreshed');

    // Dark mode and CSS variable changes push an appearance message to the frame.
    document.documentElement.classList.add('dark');
    document.documentElement.style.setProperty('--primary', '#fedcba');
    resolvedAppearance.value = 'dark';
    await nextTick();
    await new Promise((resolveTimer) => setTimeout(resolveTimer, 20));

    expect(messages).toContainEqual({
        type: 'appearance',
        dark: true,
        theme: expect.objectContaining({ '--primary': '#fedcba' }),
    });

    // Disposing on scope stop closes the bridge and ignores further messages.
    scope.stop();
    port.postMessage({ type: 'resize', height: 900 });
    await new Promise((resolveTimer) => setTimeout(resolveTimer, 20));
    expect(page.height.value).toBe(620);
});
