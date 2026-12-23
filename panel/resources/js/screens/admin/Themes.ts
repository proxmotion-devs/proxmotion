import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    ref,
    shallowRef,
    onScopeDispose,
    inject,
    type InjectionKey,
    type ShallowRef,
} from 'vue';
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
        replaces?: string | null;
        preview: string | null;
    } | null;
    updates: { name: string; version: string; notes: string }[] | null;
};
type Action = 'inspect' | 'install' | 'activate' | 'updates' | 'remove';

export type Pending = {
    action: 'install' | 'activate' | 'remove';
    key: string;
    title: string;
    description: string;
    inspection?: Props['inspection'];
    accept: () => void;
    dismiss: () => void;
};
export const themeConfirmation: InjectionKey<ShallowRef<Pending | undefined>> =
    Symbol('themeConfirmation');
export function useThemes(props: Props) {
    const form = useForm({
        action: '',
        key: '',
        package: null as File | null,
        digest: '',
        trusted: false,
        replaces: '',
    });
    const inspecting = ref(false);
    const input = ref<HTMLInputElement>();
    let reviewed: { file: File; digest: string } | undefined;
    const pending = inject(
        themeConfirmation,
        () => shallowRef<Pending>(),
        true,
    );
    const dialogOpen = computed({
        get: () => !!pending.value,
        set: (open: boolean) => {
            if (!open) pending.value = undefined;
        },
    });
    function confirm() {
        pending.value?.accept();
    }
    function clear() {
        pending.value = undefined;
        reviewed = undefined;
        inspecting.value = false;
        form.defaults({
            action: '',
            key: '',
            package: null,
            digest: '',
            trusted: false,
            replaces: '',
        });
        form.reset();
        form.clearErrors();
        if (input.value) input.value.value = '';
    }
    function cancel() {
        if (!form.processing) clear();
    }
    onScopeDispose(clear);
    function submit(action: Action, key = '') {
        if (!pending.value) send(action, key, false);
    }
    function send(action: Action, key: string, confirmed: boolean) {
        if (form.processing && !(action === 'install' && !confirmed)) return;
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
            !confirmed &&
            (action === 'install' ||
                action === 'activate' ||
                action === 'remove')
        ) {
            const labels = {
                install: 'Confirm installation',
                activate: key === 'default' ? 'Restore default' : 'Activate',
                remove: 'Uninstall',
            };
            const message =
                action === 'install'
                    ? trans(
                          'Do you trust this publisher and the theme code with access to administrator data?',
                      )
                    : action === 'activate'
                      ? trans(
                            'Switch the theme for everyone, including the sign-in page?',
                        )
                      : trans('Uninstall this theme version?');
            const target =
                action === 'install'
                    ? `${props.inspection?.key} · ${props.inspection?.publisher}`
                    : key;
            const review = reviewed;
            const request: Pending = {
                action,
                key,
                inspection: action === 'install' ? props.inspection : null,
                accept() {
                    if (pending.value !== request) return;
                    pending.value = undefined;
                    if (action === 'install' && review !== reviewed) return;
                    send(action, key, true);
                },
                dismiss() {
                    if (pending.value !== request) return;
                    pending.value = undefined;
                    if (action === 'install') clear();
                },
                title: labels[action],
                description: `${target} — ${message}`,
            };
            pending.value = request;
            return;
        }
        form.trusted = action === 'install' && confirmed;
        form.replaces =
            action === 'install' ? (props.inspection?.replaces ?? '') : '';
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
                const inspection = (
                    page.props.manage as Props | null | undefined
                )?.inspection;
                if (
                    action === 'inspect' &&
                    file &&
                    file === form.package &&
                    inspection?.digest
                ) {
                    reviewed = { file, digest: inspection.digest };
                    inspecting.value = true;
                    send('install', '', false);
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
    return {
        cancel,
        form,
        inspect,
        input,
        inspecting,
        submit,
        pending,
        dialogOpen,
        confirm,
    };
}
