import { setLayoutProps } from '@inertiajs/vue3';
import { computed, ref, watchEffect } from 'vue';
import type { TwoFactorConfigContent } from '@/types';

export function useTwoFactorChallenge() {
    const showRecoveryInput = ref<boolean>(false);
    const code = ref<string>('');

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

    const toggleRecoveryMode = (clearErrors: () => void): void => {
        showRecoveryInput.value = !showRecoveryInput.value;
        clearErrors();
        code.value = '';
    };
    return { showRecoveryInput, code, authConfigContent, toggleRecoveryMode };
}
