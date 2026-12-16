import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { store } from '@/routes/admin/themes';

export type Theme = {
    key: string;
    name: string;
    version: string | null;
    parent: string | null;
    publisher: string | null;
    package: boolean;
    available: boolean;
    preview: string | null;
};
export type Props = {
    themes: Theme[];
    selected: string;
    active: string;
    forced: boolean;
    feed: boolean;
    devServer?: boolean;
    inspection: {
        key: string;
        name: string;
        publisher: string;
        size: number;
        digest: string;
        preview: string | null;
    } | null;
    updates: { name: string; version: string; notes: string }[] | null;
};
export function useThemes(props: Props) {
    const form = useForm({
        action: '',
        key: '',
        package: null as File | null,
        digest: '',
    });
    const inspecting = ref(false);
    const input = ref<HTMLInputElement>();
    function submit(action: string, key = '') {
        if (form.processing) return;
        if (
            action === 'activate' &&
            !window.confirm(
                trans(
                    'Switch the theme for everyone, including the sign-in page?',
                ),
            )
        )
            return;
        if (
            action === 'remove' &&
            !window.confirm(trans('Uninstall this theme version?'))
        )
            return;
        form.action = action;
        form.key = key;
        form.digest =
            action === 'install' ? (props.inspection?.digest ?? '') : '';
        if (!['inspect', 'install'].includes(action)) form.package = null;
        form.post(store().url, {
            preserveScroll: true,
            onSuccess: () => {
                inspecting.value = action === 'inspect';
                if (action !== 'inspect') {
                    form.reset();
                    if (input.value) input.value.value = '';
                }
            },
        });
    }
    function inspect(event: Event) {
        inspecting.value = false;
        form.package = (event.target as HTMLInputElement).files?.[0] ?? null;
        if (input.value) input.value.value = '';
        if (form.package) submit('inspect');
    }
    return { form, inspect, input, inspecting, submit };
}
