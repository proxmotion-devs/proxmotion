<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    useAccountSecurity,
    usePasskeyManagement,
    usePasskeyRegistration,
    useTwoFactorSettings,
    type AccountSecurityProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<AccountSecurityProps>();
const { form, submit } = useAccountSecurity();
const {
    open,
    visible,
    verification,
    action,
    errors,
    start,
    stop,
    verify,
    toggleCodes,
    regenerate,
    manualSetupKey,
    recoveryCodesList,
} = useTwoFactorSettings(props);
const { name, handleSubmit, isLoading, isSupported, error } =
    usePasskeyRegistration(props);
const { remove, deleting } = usePasskeyManagement(props);
const selected = ref<number | null>(null);
</script>
<template>
    <Head :title="$t('Security settings')" />
    <section>
        <h1>{{ $t('Security settings') }}</h1>
        <p v-if="twoFactorRequired" role="status">
            {{
                $t(
                    'Set up two-factor authentication to open the admin panel. Changing your password and adding passkeys can wait.',
                )
            }}
        </p>
        <section v-if="canManageTwoFactor">
            <h2>{{ $t('Two-factor authentication') }}</h2>
            <button
                v-if="!twoFactorEnabled"
                :disabled="action.processing || open"
                @click="start"
            >
                {{ $t('Enable 2FA') }}
            </button>
            <section v-else>
                <button :disabled="action.processing" @click="stop">
                    {{ $t('Disable 2FA') }}
                </button>
                <button @click="toggleCodes">
                    {{
                        $t(
                            visible
                                ? 'Hide recovery codes'
                                : 'View recovery codes',
                        )
                    }}
                </button>
                <section v-if="visible">
                    <code v-for="value in recoveryCodesList" :key="value">{{
                        value
                    }}</code
                    ><button
                        :disabled="
                            action.processing || !recoveryCodesList.length
                        "
                        @click="regenerate"
                    >
                        {{ $t('Regenerate codes') }}
                    </button>
                </section>
            </section>
            <section v-if="open">
                <p>
                    {{
                        $t(
                            'To finish enabling two-factor authentication, scan the QR code or enter the setup key in your authenticator app',
                        )
                    }}
                </p>
                <code>{{ manualSetupKey }}</code>
                <form
                    v-if="requiresConfirmation && !twoFactorEnabled"
                    @submit.prevent="verify"
                >
                    <label
                        >{{ $t('Authentication code')
                        }}<input
                            required
                            pattern="[0-9]{6}"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            v-model="verification.code"
                    /></label>
                    <p role="alert">{{ verification.errors.code }}</p>
                    <button :disabled="verification.processing">
                        {{ $t('Continue') }}
                    </button>
                </form>
                <button @click="open = false">{{ $t('Close') }}</button>
            </section>
            <p v-for="message in errors" :key="message" role="alert">
                {{ $t(message) }}
            </p>
        </section>
        <form method="post" @submit.prevent="submit">
            <label
                >{{ $t('Current password')
                }}<input
                    type="password"
                    required
                    v-model="form.current_password"
                    autocomplete="current-password"
            /></label>
            <label
                >{{ $t('New password')
                }}<input
                    type="password"
                    required
                    v-model="form.password"
                    :passwordrules="passwordRules"
                    autocomplete="new-password"
            /></label>
            <label
                >{{ $t('Confirm password')
                }}<input
                    type="password"
                    required
                    v-model="form.password_confirmation"
                    autocomplete="new-password"
            /></label>
            <p v-for="message in form.errors" :key="message" role="alert">
                {{ message }}
            </p>
            <button :disabled="form.processing">{{ $t('Save') }}</button>
        </form>

        <section v-if="canManagePasskeys">
            <h2>{{ $t('Passkeys') }}</h2>
            <article v-for="key in passkeys" :key="key.id">
                {{ key.name }}
                <button v-if="selected !== key.id" @click="selected = key.id">
                    {{ $t('Delete') }}
                </button>
                <template v-else
                    ><button
                        :disabled="deleting !== null"
                        @click="remove(key.id, () => (selected = null))"
                    >
                        {{ $t('Delete') }}</button
                    ><button @click="selected = null">
                        {{ $t('Cancel') }}
                    </button></template
                >
            </article>
            <form method="post" v-if="isSupported" @submit="handleSubmit">
                <label
                    >{{ $t('Passkey name') }}<input v-model="name" required
                /></label>
                <button :disabled="isLoading">{{ $t('Add passkey') }}</button>
                <p v-if="error" role="alert">{{ error }}</p>
            </form>
            <p v-else>
                {{ $t('Passkeys are not supported in this browser.') }}
            </p>
        </section>
    </section>
</template>
