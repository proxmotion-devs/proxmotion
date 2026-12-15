import type { ComputedRef, Ref } from 'vue';
import { computed, onMounted, ref } from 'vue';
import type { Appearance, ResolvedAppearance } from '@/types';

export type { Appearance, ResolvedAppearance };

export type UseAppearanceReturn = {
    appearance: Ref<Appearance>;
    resolvedAppearance: ComputedRef<ResolvedAppearance>;
    updateAppearance: (value: Appearance) => void;
};

export function updateTheme(value: Appearance): void {
    if (typeof window === 'undefined') {
        return;
    }

    document.documentElement.classList.toggle(
        'dark',
        value === 'system' ? prefersDark() : value === 'dark',
    );
}

const setCookie = (name: string, value: string, days = 365) => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;

    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const mediaQuery = () => {
    if (typeof window === 'undefined') {
        return null;
    }

    return window.matchMedia('(prefers-color-scheme: dark)');
};

const getStoredAppearance = () => {
    if (typeof window === 'undefined') {
        return null;
    }

    return localStorage.getItem('appearance') as Appearance | null;
};

const appearance = ref<Appearance>('system');
const systemDark = ref(false);
let systemQuery: MediaQueryList | null = null;
const prefersDark = () => (systemQuery ?? mediaQuery())?.matches ?? false;

function handleSystemThemeChange(event: MediaQueryListEvent) {
    systemDark.value = event.matches;
    if (appearance.value === 'system') {
        document.documentElement.classList.toggle('dark', event.matches);
    }
}

export function initializeTheme(): void {
    if (typeof window === 'undefined') return;
    if (!systemQuery) {
        systemQuery = mediaQuery();
        systemQuery?.addEventListener('change', handleSystemThemeChange);
        import.meta.hot?.dispose(() => {
            systemQuery?.removeEventListener('change', handleSystemThemeChange);
            systemQuery = null;
        });
    }
    systemDark.value = prefersDark();
    appearance.value = getStoredAppearance() || 'system';
    updateTheme(appearance.value);
}

export function useAppearance(): UseAppearanceReturn {
    onMounted(() => {
        if (!systemQuery) initializeTheme();
    });

    const resolvedAppearance = computed<ResolvedAppearance>(() => {
        if (appearance.value === 'system') {
            return systemDark.value ? 'dark' : 'light';
        }

        return appearance.value;
    });

    function updateAppearance(value: Appearance) {
        if (typeof window === 'undefined') return;
        appearance.value = value;

        // Store in localStorage for client-side persistence...
        localStorage.setItem('appearance', value);

        // Store in cookie for SSR...
        setCookie('appearance', value);

        updateTheme(value);
    }

    return {
        appearance,
        resolvedAppearance,
        updateAppearance,
    };
}
