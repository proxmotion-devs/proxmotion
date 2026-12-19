import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref, onScopeDispose } from 'vue';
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
        trusted: false,
    });
    const inspecting = ref(false);
    const input = ref<HTMLInputElement>();
    let reviewed: { file: File; digest: string } | undefined;
    function clear() {
        reviewed = undefined;
        inspecting.value = false;
        form.defaults({
            action: '',
            key: '',
            package: null,
            digest: '',
            trusted: false,
        });
        form.reset();
        form.clearErrors();
        if (input.value) input.value.value = '';
    }
    function cancel() {
        if (!form.processing) clear();
    }
    onScopeDispose(clear);
    function submit(
        action: 'inspect' | 'install' | 'activate' | 'updates' | 'remove',
        key = '',
    ) {
        if (form.processing) return;
        const theme = props.themes.find((item) => item.key === key);
        switch (action) {
            case 'inspect':
                if (!form.package) return;
                break;
            case 'install':
                if (
                    !reviewed ||
                    reviewed.file !== form.package ||
                    reviewed.digest !== props.inspection?.digest
                )
                    return;
                break;
            case 'updates':
                if (!props.feed) return;
                break;
            case 'activate':
                if (
                    !theme?.available ||
                    (props.forced && key !== 'default') ||
                    (props.active === key && props.selected === key)
                )
                    return;
                break;
            case 'remove':
                if (
                    !theme?.package ||
                    props.active === key ||
                    props.selected === key
                )
                    return;
                break;
            default:
                return;
        }
        const file = form.package;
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
        form.trusted =
            action === 'install' &&
            window.confirm(
                trans(
                    'Do you trust this publisher and the theme code with access to administrator data?',
                ),
            );
        if (action === 'install' && !form.trusted) return;
        form.action = action;
        form.key = key;
        form.digest =
            action === 'install' ? (props.inspection?.digest ?? '') : '';
        if (action !== 'inspect' && action !== 'install') {
            reviewed = undefined;
            inspecting.value = false;
            form.package = null;
        }
        form.post(store().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const inspection = page.props.inspection as Props['inspection'];
                if (
                    action === 'inspect' &&
                    file &&
                    file === form.package &&
                    inspection?.digest
                ) {
                    reviewed = { file, digest: inspection.digest };
                    inspecting.value = true;
                } else clear();
            },
        });
    }
    function inspect(event: Event) {
        if (form.processing) return;
        const file = (event.target as HTMLInputElement).files?.[0] ?? null;
        clear();
        form.package = file;
        if (form.package) submit('inspect');
    }
    return { cancel, form, inspect, input, inspecting, submit };
}
