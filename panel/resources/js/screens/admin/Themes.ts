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
    affectedUsers?: number;
};
export type Publisher = { id: string; fingerprint: string; enabled: boolean };
export type Props = {
    themes: Theme[];
    selected: string;
    active: string;
    forced: boolean;
    feed: boolean;
    devServer?: boolean;
    publishers?: Publisher[];
    inspection: {
        key: string;
        name: string;
        publisher: string | null;
        appearance?: boolean;
        official?: boolean;
        newPublisherFingerprint?: string | null;
        size: number;
        digest: string;
        replaces?: string | null;
        preview: string | null;
    } | null;
    updates: { name: string; version: string; notes: string }[] | null;
};
type PublisherAction = 'revoke-publisher' | 'restore-publisher';
type Action =
    | 'inspect'
    | 'install'
    | 'activate'
    | 'updates'
    | 'remove'
    | PublisherAction;

export type Pending = {
    action: 'install' | 'activate' | 'remove' | PublisherAction;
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
        publisher: '',
        publisher_key: '',
        publisher_fingerprint: '',
    });
    const inspecting = ref(false);
    const input = ref<HTMLInputElement>();
    const publisherKey = ref('');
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
            publisher: '',
            publisher_key: '',
            publisher_fingerprint: '',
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
        const publisher = props.publishers?.find((item) => item.id === key);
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
            case 'revoke-publisher':
            case 'restore-publisher':
                if (
                    !publisher ||
                    publisher.enabled !== (action === 'revoke-publisher')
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
                action === 'remove' ||
                action === 'revoke-publisher' ||
                action === 'restore-publisher')
        ) {
            const labels = {
                install: props.inspection?.newPublisherFingerprint
                    ? 'Trust publisher and install'
                    : 'Confirm installation',
                activate: key === 'default' ? 'Restore default' : 'Activate',
                remove: 'Uninstall',
                'revoke-publisher': 'Revoke publisher trust',
                'restore-publisher': 'Restore publisher trust',
            };
            const message =
                action === 'install'
                    ? props.inspection?.appearance
                        ? trans(
                              'Install this appearance theme? You can activate it after installation.',
                          )
                        : trans(
                              'Do you trust this publisher and the theme code with access to administrator data?',
                          )
                    : action === 'activate'
                      ? trans(
                            'Switch the theme for everyone, including the sign-in page?',
                        )
                      : action === 'revoke-publisher'
                        ? trans('Disable all packages from this publisher?')
                        : action === 'restore-publisher'
                          ? trans(
                                'Trust packages signed with this publisher key again?',
                            )
                          : trans(
                                'Uninstall this theme version? Users who will return to the panel theme: :count.',
                                { count: String(theme?.affectedUsers ?? 0) },
                            );
            const target =
                action === 'install'
                    ? [props.inspection?.key, props.inspection?.publisher]
                          .filter(Boolean)
                          .join(' · ')
                    : publisher &&
                        (action === 'revoke-publisher' ||
                            action === 'restore-publisher')
                      ? String(key) + ' · SHA-256 ' + publisher.fingerprint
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
        const publisherAction =
            action === 'revoke-publisher' || action === 'restore-publisher';
        form.trusted = confirmed && (action === 'install' || publisherAction);
        form.publisher = publisherAction ? key : '';
        form.publisher_fingerprint =
            action === 'install'
                ? (props.inspection?.newPublisherFingerprint ?? '')
                : publisherAction
                  ? (publisher?.fingerprint ?? '')
                  : '';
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
            form.publisher_key = '';
        }
        form.post(store().url, {
            preserveScroll: true,
            onError: () => {
                if (action === 'inspect' && input.value) input.value.value = '';
            },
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
        form.publisher_key = publisherKey.value.trim();
        form.package = file;
        if (form.package) submit('inspect');
    }
    return {
        cancel,
        form,
        inspect,
        input,
        publisherKey,
        inspecting,
        submit,
        pending,
        dialogOpen,
        confirm,
    };
}
