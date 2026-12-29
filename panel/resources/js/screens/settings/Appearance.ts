import { router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import {
    settings as saveSettings,
    theme as saveTheme,
} from '@/routes/appearance';

export type ThemeChoice = {
    key: string;
    name: string;
    version: string | null;
    preview?: string | null;
};

export type ThemeSettingValue = string | number | boolean | null;

/** One setting of the active theme, its texts already translated (docs/adr/0113). */
export type ThemeSettingField = {
    key: string;
    type:
        | 'select'
        | 'segmented'
        | 'boolean'
        | 'color'
        | 'number'
        | 'range'
        | 'text';
    label: string;
    description: string | null;
    group: string | null;
    default: ThemeSettingValue;
    options: { value: string; label: string }[];
    min: number | null;
    max: number | null;
    step: number | null;
    unit: string;
    maxLength: number;
};

export type Props = {
    /** What the theme in use lets its user adjust. */
    themeSettingsForm?: {
        theme: string;
        name: string;
        fields: ThemeSettingField[];
    };
    /** Shared with every page: the values in use. */
    themeSettings?: { values: Record<string, ThemeSettingValue>; css: string };
    themes?: ThemeChoice[];
    /** The user's own theme, or null to follow the panel's (docs/adr/0067 §4). */
    theme?: string | null;
    panelTheme?: string;
    themeLocked?: boolean;
    /** Whether this viewer can open panel theme management. */
    manageThemes?: boolean;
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

/** The form for the settings of the theme in use (docs/adr/0113). */
export function useThemeSettings(props: Readonly<Props>) {
    const fields = computed(() => props.themeSettingsForm?.fields ?? []);
    const current = () =>
        Object.fromEntries(
            fields.value.map((field) => [
                field.key,
                props.themeSettings?.values[field.key] ?? field.default,
            ]),
        );
    const form = useForm<{
        theme: string;
        values: Record<string, ThemeSettingValue> | null;
    }>({
        theme: props.themeSettingsForm?.theme ?? 'default',
        values: current(),
    });

    // Another theme or saved values: start from what the server holds now.
    const restart = () => {
        form.defaults({
            theme: props.themeSettingsForm?.theme ?? 'default',
            values: current(),
        });
        form.reset();
    };
    // A refused value answers with the same values and keeps the entries.
    watch(
        () => JSON.stringify([props.themeSettingsForm, props.themeSettings]),
        restart,
    );
    useUnsavedChanges(() => form.isDirty);

    const groups = computed(() => {
        const list: { label: string | null; fields: ThemeSettingField[] }[] =
            [];
        for (const field of fields.value) {
            const group = list.find((entry) => entry.label === field.group);
            if (group) group.fields.push(field);
            else list.push({ label: field.group, fields: [field] });
        }
        return list;
    });

    const submit = (defaults: boolean) =>
        form
            .transform((data) => (defaults ? { ...data, values: null } : data))
            .put(saveSettings().url, {
                preserveScroll: true,
                onSuccess: () => nextTick(restart),
            });

    return {
        name: computed(() => props.themeSettingsForm?.name ?? ''),
        groups,
        value: (key: string): ThemeSettingValue => form.values?.[key] ?? null,
        set: (key: string, value: ThemeSettingValue) => {
            form.values = { ...form.values, [key]: value };
        },
        error: (key: string): string | undefined =>
            (form.errors as Record<string, string>)[`values.${key}`],
        formError: computed(
            () => (form.errors as Record<string, string>).values,
        ),
        dirty: computed(() => form.isDirty),
        pending: computed(() => form.processing),
        /** Whether anything differs from the theme's own values. */
        adjusted: computed(() =>
            fields.value.some(
                (field) =>
                    (props.themeSettings?.values[field.key] ??
                        field.default) !== field.default,
            ),
        ),
        save: () => submit(false),
        /** Back to the values of the theme. */
        useDefaults: () => submit(true),
    };
}
