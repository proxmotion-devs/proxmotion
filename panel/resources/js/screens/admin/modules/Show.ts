import { router, setLayoutProps, usePage } from '@inertiajs/vue3';
import {
    getCurrentInstance,
    getCurrentScope,
    onBeforeUnmount,
    onScopeDispose,
    readonly,
    ref,
    watch,
    type Ref,
} from 'vue';
import { toast } from 'vue-sonner';
import { useAppearance } from '@/composables/useAppearance';
import { usePermissions } from '@/composables/usePanelContext';
import {
    createModuleBridge,
    type ModuleAppearance,
    type ModuleBridge,
} from '@/lib/moduleBridge';
import { index as extensionsIndex } from '@/routes/admin/extensions';

const HANDSHAKE_TIMEOUT_MS = 15_000;
const INITIAL_HEIGHT = 360;

const THEME_VARIABLES = [
    '--background',
    '--foreground',
    '--card',
    '--card-foreground',
    '--popover',
    '--popover-foreground',
    '--primary',
    '--primary-foreground',
    '--secondary',
    '--secondary-foreground',
    '--muted',
    '--muted-foreground',
    '--accent',
    '--accent-foreground',
    '--destructive',
    '--destructive-foreground',
    '--border',
    '--input',
    '--ring',
    '--radius',
    '--font-sans',
    '--chart-1',
    '--chart-2',
    '--chart-3',
    '--chart-4',
    '--chart-5',
    '--series-1',
    '--series-2',
    '--status-success',
    '--status-success-foreground',
    '--status-success-fill',
    '--status-warning',
    '--status-warning-foreground',
    '--status-warning-text',
    '--status-warning-border',
    '--status-warning-fill',
    '--status-danger',
    '--status-danger-foreground',
    '--status-danger-text',
    '--status-neutral',
    '--status-neutral-foreground',
    '--guide',
    '--guide-icon',
    '--guide-link',
    '--sidebar-background',
    '--sidebar-foreground',
    '--sidebar-primary',
    '--sidebar-primary-foreground',
    '--sidebar-accent',
    '--sidebar-accent-foreground',
    '--sidebar-border',
    '--sidebar-ring',
    '--sidebar',
] as const;

export type ModuleSummary = {
    key: string;
    name: string;
    version: string;
    publisher: string;
};

export type ModulePage = {
    resource?: { type: 'server' | 'node'; uuid: string };
    key: string;
    path: string;
    title: string;
};

export type ModuleNavPage = ModulePage & {
    href: string;
    current: boolean;
};

export type ModuleUser = {
    name: string;
    locale: string;
    act: boolean;
};

export type ModuleFrameState = 'loading' | 'ready' | 'failed';

export type Props = {
    module: ModuleSummary;
    page: ModulePage;
    pages: ModuleNavPage[];
    frame: string;
    base: string;
    api: string;
    user: ModuleUser;
};

function currentPageHref(props: Readonly<Props>): string {
    const active = props.pages.find((entry) => entry.current);
    if (active) {
        return active.href;
    }
    const base = props.base.replace(/\/+$/, '');
    return props.page.path === '/'
        ? base
        : `${base}/${props.page.path.replace(/^\/+/, '')}`;
}

function allowedBelowBase(destination: string, base: string): string | null {
    const trimmedBase = base.replace(/\/+$/, '');
    if (trimmedBase === '') {
        return null;
    }
    try {
        const origin =
            typeof window !== 'undefined' && window.location?.origin
                ? window.location.origin
                : 'http://localhost';
        const baseUrl = new URL(trimmedBase, origin);
        if (baseUrl.origin !== origin) {
            return null;
        }
        const target = new URL(destination, origin);
        const basePath = baseUrl.pathname.replace(/\/+$/, '');
        if (
            target.origin !== origin ||
            (target.pathname !== basePath &&
                !target.pathname.startsWith(`${basePath}/`)) ||
            target.pathname === `${basePath}/-` ||
            target.pathname.startsWith(`${basePath}/-/`)
        ) {
            return null;
        }
        return `${target.pathname}${target.search}`;
    } catch {
        return null;
    }
}

function readThemeVariables(): Record<string, string> {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return {};
    }
    const root = document.documentElement;
    const computedStyle = window.getComputedStyle(root);
    const names = new Set<string>(THEME_VARIABLES);

    for (let index = 0; index < root.style.length; index += 1) {
        const name = root.style[index];
        if (name?.startsWith('--')) {
            names.add(name);
        }
    }

    const settingsCss = document.getElementById('theme-settings')?.textContent;
    if (settingsCss) {
        for (const match of settingsCss.matchAll(
            /(--[a-z][a-z0-9-]{0,62})\s*:/gi,
        )) {
            names.add(match[1]);
        }
    }

    const theme: Record<string, string> = {};
    for (const name of names) {
        const value =
            computedStyle.getPropertyValue(name).trim() ||
            root.style.getPropertyValue(name).trim();
        if (value !== '') {
            theme[name] = value;
        }
    }
    return theme;
}

/** One page of an installed panel module inside a sandboxed iframe (docs/adr/0115 §6). */
export function useModulePage(
    props: Readonly<Props>,
    frameRef: Ref<HTMLIFrameElement | null | undefined>,
) {
    const inertiaPage = usePage();
    const { can } = usePermissions();
    const { resolvedAppearance } = useAppearance();
    const state = ref<ModuleFrameState>('loading');
    const height = ref(INITIAL_HEIGHT);
    const attempt = ref(0);

    let bridge: ModuleBridge | null = null;
    let handshakeTimer: ReturnType<typeof setTimeout> | null = null;
    let observer: MutationObserver | null = null;
    let stopped = false;

    const readAppearance = (): ModuleAppearance => ({
        dark:
            (typeof document !== 'undefined' &&
                document.documentElement.classList.contains('dark')) ||
            resolvedAppearance.value === 'dark',
        theme: readThemeVariables(),
    });

    function clearHandshakeTimer(): void {
        if (handshakeTimer !== null) {
            clearTimeout(handshakeTimer);
            handshakeTimer = null;
        }
    }

    function stopBridge(): void {
        clearHandshakeTimer();
        bridge?.dispose();
        bridge = null;
    }

    function syncAppearance(): void {
        if (stopped || bridge === null) {
            return;
        }
        bridge.appearance(readAppearance());
    }

    function startBridge(frame: HTMLIFrameElement): void {
        stopBridge();
        if (stopped || typeof window === 'undefined') {
            return;
        }

        state.value = 'loading';
        handshakeTimer = setTimeout(() => {
            handshakeTimer = null;
            if (state.value === 'loading') {
                state.value = 'failed';
                bridge?.dispose();
                bridge = null;
            }
        }, HANDSHAKE_TIMEOUT_MS);

        bridge = createModuleBridge({
            frame,
            api: props.api,
            base: props.base,
            init: () => {
                const currentAppearance = readAppearance();
                return {
                    page: { ...props.page },
                    locale: props.user.locale,
                    dark: currentAppearance.dark,
                    theme: currentAppearance.theme,
                    user: { ...props.user },
                };
            },
            navigate: (destination) => {
                const safe = allowedBelowBase(destination, props.base);
                if (safe !== null) {
                    router.visit(safe);
                }
            },
            toast: (tone, text) => {
                toast[tone](text);
            },
            resize: (nextHeight) => {
                height.value = nextHeight;
            },
            onEntry: (loaded) => {
                if (state.value !== 'loading') return;
                clearHandshakeTimer();
                state.value = loaded ? 'ready' : 'failed';
                if (!loaded) stopBridge();
            },
        });
    }

    const stopBreadcrumbWatch = watch(
        () => [
            props.module.name,
            props.base,
            props.page.title,
            props.page.path,
            props.page.resource?.uuid,
            currentPageHref(props),
            props.pages[0]?.href,
            can('extensions.view'),
        ],
        () => {
            setLayoutProps({
                breadcrumbs: [
                    ...(can('extensions.view')
                        ? [{ title: 'Extensions', href: extensionsIndex() }]
                        : []),
                    {
                        title: props.module.name,
                        href: {
                            url: props.pages[0]?.href ?? currentPageHref(props),
                            method: 'get',
                        },
                        literal: true,
                    },
                    {
                        title: props.page.title,
                        href: { url: currentPageHref(props), method: 'get' },
                        literal: true,
                    },
                ],
            });
        },
        { immediate: true },
    );

    const stopFrameWatch = watch(
        () =>
            [
                frameRef.value ?? null,
                props.frame,
                props.api,
                props.base,
                attempt.value,
                props.page.resource?.uuid,
            ] as const,
        ([frame], previous) => {
            if (!frame) {
                stopBridge();
                return;
            }
            if (
                previous &&
                previous[0] === frame &&
                (previous[4] !== attempt.value ||
                    previous[5] !== props.page.resource?.uuid)
            ) {
                frame.src = props.frame;
            }
            startBridge(frame);
        },
        { immediate: true },
    );

    const stopAppearanceWatch = watch(
        () => [
            resolvedAppearance.value,
            inertiaPage.props?.themeSettings?.css,
            inertiaPage.props?.branding?.color,
        ],
        syncAppearance,
    );

    if (
        typeof MutationObserver === 'function' &&
        typeof document !== 'undefined'
    ) {
        observer = new MutationObserver(syncAppearance);
        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['class', 'style'],
        });
        const themeStyle = document.getElementById('theme-settings');
        if (themeStyle) {
            observer.observe(themeStyle, {
                childList: true,
                characterData: true,
                subtree: true,
            });
        }
    }

    function dispose(): void {
        if (stopped) {
            return;
        }
        stopped = true;
        stopBreadcrumbWatch();
        stopFrameWatch();
        stopAppearanceWatch();
        observer?.disconnect();
        observer = null;
        stopBridge();
    }

    if (getCurrentInstance()) {
        onBeforeUnmount(dispose);
    } else if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    function loadAgain(): void {
        if (stopped) {
            return;
        }
        stopBridge();
        state.value = 'loading';
        attempt.value += 1;
    }

    return {
        state: readonly(state),
        height: readonly(height),
        attempt: readonly(attempt),
        loadAgain,
    };
}
