<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

import PasskeyVerify from '@/components/PasskeyVerify.vue';

defineProps<{ hasPasskeys?: boolean }>();

defineOptions({
    layout: {
        title: 'Confirm password',
        description:
            'This is a secure area of the application. Please confirm your password before continuing.',
    },
});
import { useConfirmPassword } from '@proxmotion/theme-sdk';

const { form, submit } = useConfirmPassword();
</script>

<template>
    <Head title="Confirm password" />

    <PasskeyVerify
        v-if="hasPasskeys"
        mode="confirm"
        :label="$t('Confirm with passkey')"
        :loading-label="$t('Confirming...')"
        :separator="$t('Or confirm with password')"
    />

    <form method="post" @submit.prevent="submit">
        <div class="space-y-6">
            <div class="grid gap-2">
                <Label htmlFor="password">{{ $t('Password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    v-model="form.password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="current-password"
                    autofocus
                />

                <InputError :message="form.errors.password" />
            </div>

            <div class="flex items-center">
                <Button
                    class="w-full"
                    :disabled="form.processing"
                    data-test="confirm-password-button"
                >
                    <Spinner v-if="form.processing" />
                    {{ $t('Confirm password') }}
                </Button>
            </div>
        </div>
    </form>
</template>
