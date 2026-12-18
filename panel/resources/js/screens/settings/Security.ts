import { router, useForm } from '@inertiajs/vue3';
import { usePasskeyRegister } from '@laravel/passkeys/vue';
import {
    ref,
    watch,
    onScopeDispose,
    provide,
    inject,
    type InjectionKey,
} from 'vue';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { edit } from '@/routes/security';
import {
    enable,
    disable,
    confirm,
    regenerateRecoveryCodes,
} from '@/routes/two-factor';
import type { Passkey } from '@/types/auth';

export type ManagePasskeysProps = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

export type ManageTwoFactorProps = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    /** Required by the panel and not set up yet (EnsureTwoFactorIsEnabled). */
    twoFactorRequired?: boolean;
};

// oxfmt-ignore
export type Props = {
    passwordRules: string;
} & ManagePasskeysProps &
    ManageTwoFactorProps;

export const securityLink = () => edit();
export function useAccountSecurity() {
    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });
    function clear() {
        form.current_password = '';
        form.password = '';
        form.password_confirmation = '';
    }
    onScopeDispose(clear);
    function submit() {
        if (!form.processing)
            form.submit(SecurityController.update(), {
                preserveScroll: true,
                onSuccess: clear,
                onFinish: clear,
            });
    }
    return { form, submit };
}

const context: InjectionKey<ReturnType<typeof useTwoFactorSettings>> =
    Symbol('twoFactor');
export function useTwoFactorControls() {
    const controls = inject(context);
    if (!controls) throw new Error('Missing two-factor settings');
    return controls;
}
export function useTwoFactorSettings(props: Readonly<ManageTwoFactorProps>) {
    const data = useTwoFactorAuth();
    const open = ref(false),
        visible = ref(false);
    const action = useForm({}),
        verification = useForm({ code: '' });
    let disposed = false;
    function clear() {
        open.value = false;
        visible.value = false;
        verification.code = '';
        verification.clearErrors();
        data.clearTwoFactorAuthData();
    }
    onScopeDispose(() => {
        disposed = true;
        clear();
    });
    watch(() => props.canManageTwoFactor, clear, { flush: 'sync' });
    watch(
        () => props.twoFactorEnabled,
        (enabled) => {
            if (!enabled) clear();
        },
    );
    watch(
        open,
        (value) => {
            if (value && props.canManageTwoFactor) {
                void data.fetchSetupData();
            } else {
                verification.code = '';
                verification.clearErrors();
                data.clearSetupData();
            }
        },
        { flush: 'sync' },
    );
    function start() {
        if (
            !props.canManageTwoFactor ||
            props.twoFactorEnabled ||
            action.processing
        )
            return;
        action.submit(enable(), {
            onSuccess: () => {
                if (!disposed && props.canManageTwoFactor) open.value = true;
            },
        });
    }
    function stop() {
        if (
            props.canManageTwoFactor &&
            props.twoFactorEnabled &&
            !action.processing
        )
            action.submit(disable(), { onSuccess: clear });
    }
    function verify() {
        if (
            props.canManageTwoFactor &&
            open.value &&
            !verification.processing &&
            verification.code.length === 6
        )
            verification.submit(confirm(), {
                errorBag: 'confirmTwoFactorAuthentication',
                onSuccess: clear,
                onFinish: () => {
                    verification.code = '';
                },
            });
    }
    async function toggleCodes() {
        if (!props.canManageTwoFactor || !props.twoFactorEnabled) return;
        visible.value = !visible.value;
        if (visible.value) await data.fetchRecoveryCodes();
        else data.clearTwoFactorAuthData();
    }
    function regenerate() {
        if (
            props.canManageTwoFactor &&
            props.twoFactorEnabled &&
            visible.value &&
            !action.processing
        )
            action.submit(regenerateRecoveryCodes(), {
                preserveScroll: true,
                onSuccess: () => {
                    if (visible.value && !disposed)
                        return data.fetchRecoveryCodes();
                },
            });
    }
    const controls = {
        open,
        visible,
        action,
        verification,
        start,
        stop,
        verify,
        toggleCodes,
        regenerate,
        qrCodeSvg: data.qrCodeSvg,
        manualSetupKey: data.manualSetupKey,
        errors: data.errors,
        recoveryCodesList: data.recoveryCodesList,
    };
    provide(context, controls);
    return controls;
}
export function usePasskeyManagement(props: Readonly<ManagePasskeysProps>) {
    const deleting = ref<number | null>(null);
    function remove(id: number, onError: () => void) {
        if (
            !props.canManagePasskeys ||
            deleting.value !== null ||
            !props.passkeys?.some((key) => key.id === id)
        ) {
            onError();
            return;
        }
        deleting.value = id;
        router.delete(destroy.url(id), {
            preserveScroll: true,
            onError,
            onFinish: () => {
                deleting.value = null;
            },
        });
    }
    return { remove, deleting };
}
export function usePasskeyRegistration(props: Readonly<ManagePasskeysProps>) {
    let disposed = false;
    onScopeDispose(() => {
        disposed = true;
    });
    const getDefaultPasskeyName = () => {
        const ua = navigator.userAgent;

        const browser = [
            { pattern: /Edg|Edge/, name: 'Edge' },
            { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
            { pattern: /Firefox|FxiOS/, name: 'Firefox' },
            { pattern: /Chrome|CriOS/, name: 'Chrome' },
            { pattern: /Safari/, name: 'Safari' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        const os = [
            { pattern: /iPhone/, name: 'iPhone' },
            { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
            { pattern: /Android/, name: 'Android' },
            { pattern: /Mac/, name: 'Mac' },
            { pattern: /Windows/, name: 'Windows' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        return [browser, os].filter(Boolean).join(' on ') || '';
    };

    const name = ref(getDefaultPasskeyName());
    const showForm = ref(false);

    const { register, isLoading, error, isSupported } = usePasskeyRegister({
        onSuccess: () => {
            name.value = '';
            showForm.value = false;
            if (!disposed) router.reload();
        },
    });

    const handleSubmit = async (event: Event) => {
        event.preventDefault();

        if (
            disposed ||
            !props.canManagePasskeys ||
            isLoading.value ||
            !name.value.trim()
        ) {
            return;
        }

        await register(name.value);
    };

    const handleCancel = () => {
        showForm.value = false;
        name.value = '';
    };

    return {
        name,
        showForm,
        isLoading,
        error,
        isSupported,
        handleSubmit,
        handleCancel,
    };
}
