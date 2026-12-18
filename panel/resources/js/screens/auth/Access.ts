import { useForm, router } from '@inertiajs/vue3';
import { onScopeDispose, watch } from 'vue';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import {
    index as options,
    store as verify,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import { login, logout } from '@/routes';
import { store as authenticate } from '@/routes/login';
import { store as confirm } from '@/routes/password/confirm';
import { email, request, update } from '@/routes/password';
import { send } from '@/routes/verification';
import type { Props as ResetProps } from './ResetPassword';
import type { Props as LoginProps } from './Login';

export function usePasskeyChallenge(mode: 'login' | 'confirm') {
    let disposed = false;
    onScopeDispose(() => {
        disposed = true;
    });
    const challenge = usePasskeyVerify({
        ...(mode === 'confirm'
            ? { routes: { options: options().url, submit: verify().url } }
            : {}),
        onSuccess: (response) => {
            if (!disposed) router.visit(response.redirect ?? '/admin');
        },
    });
    return challenge;
}
export function useLogin(props: Readonly<LoginProps>) {
    const form = useForm({ email: '', password: '', remember: false });
    const clear = () => {
        form.password = '';
    };
    onScopeDispose(clear);
    function submit() {
        if (!form.processing)
            form.submit(authenticate(), { onSuccess: clear, onFinish: clear });
    }
    return {
        form,
        submit,
        loginForm: authenticate.form(),
        resetPassword: () => (props.canResetPassword ? request() : undefined),
    };
}
export function useConfirmPassword() {
    const form = useForm({ password: '' });
    const clear = () => {
        form.password = '';
    };
    onScopeDispose(clear);
    function submit() {
        if (!form.processing)
            form.submit(confirm(), { onSuccess: clear, onFinish: clear });
    }
    return { form, submit };
}
export function useForgotPassword() {
    const form = useForm({ email: '' });
    function submit() {
        if (!form.processing) form.submit(email());
    }
    return { form, submit, login };
}
export function useResetPassword(props: Readonly<ResetProps>) {
    const form = useForm({
        email: props.email,
        password: '',
        password_confirmation: '',
    });
    function clear() {
        form.password = '';
        form.password_confirmation = '';
    }
    onScopeDispose(clear);
    watch(
        [() => props.token, () => props.email],
        () => {
            form.cancel();
            form.email = props.email;
            clear();
            form.clearErrors();
        },
        { flush: 'sync' },
    );
    function submit() {
        if (!form.processing && props.token)
            form.transform((data) => ({
                ...data,
                email: props.email,
                token: props.token,
            })).submit(update(), { onSuccess: clear, onFinish: clear });
    }
    return { form, submit };
}
export function useVerifyEmail() {
    const form = useForm({});
    function submit() {
        if (!form.processing) form.submit(send());
    }
    return { form, submit, logout };
}
