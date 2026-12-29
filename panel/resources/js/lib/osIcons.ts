import type { InertiaForm } from '@inertiajs/vue3';
import { computed, onScopeDispose, ref, watch } from 'vue';

/** The icon of a system or OS template (App\Domain\Infrastructure\OsIcons, docs/adr/0114). */
export type OsIcon = {
    /** Null when the panel knows none: a generic symbol is shown. */
    url: string | null;
    /** The built-in icon, for a picture that cannot be loaded. */
    fallback: string | null;
};
export type OsIconSource = 'preset' | 'upload' | 'url';
export type OsIconPreset = { value: string; label: string; url: string };
/** The icon an administrator chose for one system or template; null inherits. */
export type OsIconChoice = {
    icon_source: OsIconSource | null;
    icon_value: string | null;
};
export type OsIconForm = {
    icon_source: OsIconSource | null;
    icon_value: string | null;
    icon_file: File | null;
};

/** What a form's icon fields start with. */
export const osIconFields = (
    current?: Partial<OsIconChoice> | null,
): OsIconForm => ({
    icon_source: current?.icon_source ?? null,
    icon_value: current?.icon_value ?? null,
    icon_file: null,
});

/** Submit a form with icon fields. PHP reads files only of a POST. */
export function submitWithIcon<T extends OsIconForm>(
    form: InertiaForm<T>,
    target: { url: string; method: 'post' | 'put' | 'patch' },
    options: { preserveScroll: boolean; onSuccess: () => void },
): void {
    const file = form.icon_source === 'upload' ? form.icon_file : null;

    form.transform((data) => ({
        ...data,
        icon_file: file,
        ...(file ? { _method: target.method } : {}),
    }));
    form.submit(file ? 'post' : target.method, target.url, options);
}

/** The address an `img` shows: the icon, its fallback once that fails, else none. */
export function useOsIcon(icon: () => OsIcon | null | undefined) {
    const failed = ref<string[]>([]);
    const src = computed(
        () =>
            [icon()?.url, icon()?.fallback].find(
                (url) => url && !failed.value.includes(url),
            ) ?? null,
    );

    watch(
        () => icon()?.url,
        () => (failed.value = []),
    );

    return {
        src,
        onError: () => {
            if (src.value) {
                failed.value = [...failed.value, src.value];
            }
        },
    };
}

export type OsIconPickerProps = {
    form: OsIconForm & { errors: Partial<Record<string, string>> };
    presets: OsIconPreset[];
    /** What is saved now, so an uploaded picture can be shown and kept. */
    current?: (OsIconChoice & { icon: OsIcon }) | null;
    /** The icon shown when none is chosen here. */
    inherited?: OsIcon | null;
};

export function useOsIconPicker(props: Readonly<OsIconPickerProps>) {
    const picked = ref<string | null>(null);
    const release = () => {
        if (picked.value) {
            URL.revokeObjectURL(picked.value);
            picked.value = null;
        }
    };

    watch(
        () => props.form.icon_file,
        (file) => {
            release();
            picked.value = file ? URL.createObjectURL(file) : null;
        },
        { immediate: true },
    );
    onScopeDispose(release);

    const uploaded = computed(() =>
        props.current?.icon_source === 'upload' ? props.current.icon.url : null,
    );
    const preview = computed<OsIcon>(() => {
        const fallback = props.inherited?.fallback ?? null;

        switch (props.form.icon_source) {
            case 'preset':
                return {
                    url:
                        props.presets.find(
                            (preset) => preset.value === props.form.icon_value,
                        )?.url ?? null,
                    fallback,
                };
            case 'upload':
                return { url: picked.value ?? uploaded.value, fallback };
            case 'url':
                return {
                    url: /^https:\/\/[^/]/i.test(props.form.icon_value ?? '')
                        ? props.form.icon_value
                        : null,
                    fallback,
                };
            default:
                return props.inherited ?? { url: null, fallback: null };
        }
    });

    const choose = (source: OsIconSource | null) => {
        const form = props.form;

        if (form.icon_source === source) {
            return;
        }

        form.icon_source = source;
        // A choice looked at again starts with what is saved.
        form.icon_value =
            source !== null && props.current?.icon_source === source
                ? props.current.icon_value
                : null;
        form.icon_file = null;
    };
    const chooseFile = (event: Event) => {
        props.form.icon_file =
            (event.target as HTMLInputElement).files?.[0] ?? null;
    };

    const error = computed(
        () =>
            props.form.errors.icon_file ??
            props.form.errors.icon_value ??
            props.form.errors.icon_source,
    );

    return {
        preview,
        uploaded,
        choose,
        chooseFile,
        error,
        sourceOptions: [
            { value: null, label: 'Default' },
            { value: 'preset' as const, label: 'Built-in' },
            { value: 'upload' as const, label: 'Upload' },
            { value: 'url' as const, label: 'Web address' },
        ],
    };
}
