<script setup lang="ts">
import Notice from '@/components/admin/Notice.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import ManagePasskeys from '@/components/ManagePasskeys.vue';
import ManageTwoFactor from '@/components/ManageTwoFactor.vue';

import { Head } from '@inertiajs/vue3';
import {
    securityLink,
    useAccountSecurity,
    type AccountSecurityProps as Props,
} from '@proxmotion/theme-sdk';
const { form, submit } = useAccountSecurity();
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Security settings',
                href: securityLink(),
            },
        ],
    },
});

const props = defineProps<Props>();
</script>

<template>
    <Head title="Security settings" />

    <h1 class="sr-only">{{ $t('Security settings') }}</h1>

    <!-- Sent here because two-factor authentication is required: set it up first. -->
    <template v-if="twoFactorRequired">
        <Notice>
            {{
                $t(
                    'Set up two-factor authentication to open the admin panel. Changing your password and adding passkeys can wait.',
                )
            }}
        </Notice>
        <ManageTwoFactor
            :canManageTwoFactor="canManageTwoFactor"
            :requiresConfirmation="requiresConfirmation"
            :twoFactorEnabled="twoFactorEnabled"
        />
    </template>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Update password"
            description="Ensure your account is using a long, random password to stay secure"
        />

        <form method="post" class="space-y-6" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="current_password">{{
                    $t('Current password')
                }}</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    v-model="form.current_password"
                    class="mt-1 block w-full"
                    autocomplete="current-password"
                    :placeholder="$t('Current password')"
                />
                <InputError :message="form.errors.current_password" />
            </div>

            <div class="grid gap-2">
                <Label for="password">{{ $t('New password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    v-model="form.password"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    :placeholder="$t('New password')"
                    :passwordrules="props.passwordRules"
                />
                <InputError :message="form.errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">{{
                    $t('Confirm password')
                }}</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    v-model="form.password_confirmation"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    :placeholder="$t('Confirm password')"
                    :passwordrules="props.passwordRules"
                />
                <InputError :message="form.errors.password_confirmation" />
            </div>

            <div class="flex items-center gap-4">
                <Button
                    :disabled="form.processing"
                    data-test="update-password-button"
                >
                    {{ $t('Save') }}
                </Button>
            </div>
        </form>
    </div>

    <ManageTwoFactor
        v-if="!twoFactorRequired"
        :canManageTwoFactor="canManageTwoFactor"
        :requiresConfirmation="requiresConfirmation"
        :twoFactorEnabled="twoFactorEnabled"
    />

    <ManagePasskeys
        :canManagePasskeys="canManagePasskeys"
        :passkeys="passkeys"
    />
</template>
