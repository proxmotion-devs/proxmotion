import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { theme as saveTheme } from '@/routes/appearance';
import type { Props as ManageProps } from '@/screens/admin/Themes';

export type ThemeChoice = {
    key: string;
    name: string;
    version: string | null;
    preview?: string | null;
};

export type Props = {
    themes?: ThemeChoice[];
    /** The user's own theme, or null to follow the panel's (docs/adr/0067 §4). */
    theme?: string | null;
    panelTheme?: string;
    themeLocked?: boolean;
    /** The panel-wide theme and its packages, for those who manage them. */
    manage?: ManageProps | null;
};

/**
 * The theme an administrator uses for themself. Choosing one reloads the
 * page, since the server builds it with the chosen theme's files.
 */
export function useThemeChoice(props: Readonly<Props>) {
    const pending = ref(false);
    const selected = computed(() => props.theme ?? null);
    const choices = computed(() => props.themes ?? []);

    const choose = (key: string | null) => {
        if (pending.value || props.themeLocked || key === selected.value)
            return;
        if (key !== null && !choices.value.some((t) => t.key === key)) return;
        pending.value = true;
        router.put(
            saveTheme().url,
            { theme: key },
            {
                preserveScroll: true,
                onFinish: () => {
                    pending.value = false;
                },
            },
        );
    };

    return {
        choices,
        selected,
        panelTheme: computed(() => props.panelTheme ?? 'Default'),
        locked: computed(() => props.themeLocked === true),
        pending,
        choose,
    };
}
