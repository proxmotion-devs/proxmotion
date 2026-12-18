import { useForm, setLayoutProps } from '@inertiajs/vue3';
import { computed, ref, watchEffect, onScopeDispose } from 'vue';
import { store } from '@/routes/two-factor/login';
import type { TwoFactorConfigContent } from '@/types';

export function useTwoFactorChallenge() {
    const showRecoveryInput = ref<boolean>(false);
    const form = useForm({ code: '', recovery_code: '' });
    function clear() {
        form.code = '';
        form.recovery_code = '';
    }
    onScopeDispose(clear);
    function submit() {
        if (!form.processing)
            form.transform((data) =>
                showRecoveryInput.value
                    ? { recovery_code: data.recovery_code }
                    : { code: data.code },
            ).submit(store(), { onSuccess: clear, onFinish: clear });
    }

    const authConfigContent = computed<TwoFactorConfigContent>(() => {
        if (showRecoveryInput.value) {
            return {
                title: 'Recovery code',
                description:
                    'Please confirm access to your account by entering one of your emergency recovery codes.',
                buttonText: 'login using an authentication code',
            };
        }

        return {
            title: 'Authentication code',
            description:
                'Enter the authentication code provided by your authenticator application.',
            buttonText: 'login using a recovery code',
        };
    });

    watchEffect(() => {
        setLayoutProps({
            title: authConfigContent.value.title,
            description: authConfigContent.value.description,
        });
    });

    const toggleRecoveryMode = (): void => {
        if (form.processing) return;
        showRecoveryInput.value = !showRecoveryInput.value;
        form.clearErrors();
        clear();
    };
    return {
        showRecoveryInput,
        form,
        submit,
        authConfigContent,
        toggleRecoveryMode,
    };
}
