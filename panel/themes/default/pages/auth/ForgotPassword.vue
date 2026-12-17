<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        title: 'Forgot password',
        description: 'Enter your email to receive a password reset link',
    },
});

import {
    useForgotPassword,
    type ForgotPasswordProps as Props,
} from '@proxmotion/theme-sdk';
defineProps<Props>();
const { form, submit, login } = useForgotPassword();
</script>

<template>
    <Head title="Forgot password" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-status-success-foreground"
    >
        {{ status }}
    </div>

    <div class="space-y-6">
        <form method="post" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="email">{{ $t('Email address') }}</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    v-model="form.email"
                    autocomplete="off"
                    v-focus
                    placeholder="email@example.com"
                />
                <InputError :message="form.errors.email" />
            </div>

            <div class="my-6 flex items-center justify-start">
                <Button
                    class="w-full"
                    :disabled="form.processing"
                    data-test="email-password-reset-link-button"
                >
                    <Spinner v-if="form.processing" />
                    {{ $t('Email password reset link') }}
                </Button>
            </div>
        </form>

        <div class="space-x-1 text-center text-sm text-muted-foreground">
            <span>{{ $t('Or, return to') }}</span>
            <TextLink :href="login()">{{ $t('log in') }}</TextLink>
        </div>
    </div>
</template>
