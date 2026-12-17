<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        title: 'Email verification',
        description:
            'Please verify your email address by clicking on the link we just emailed to you.',
    },
});

import {
    useVerifyEmail,
    type VerifyEmailProps as Props,
} from '@proxmotion/theme-sdk';
defineProps<Props>();
const { form, submit, logout } = useVerifyEmail();
</script>

<template>
    <Head title="Email verification" />

    <div
        v-if="status === 'verification-link-sent'"
        class="mb-4 text-center text-sm font-medium text-status-success-foreground"
    >
        {{
            $t(
                'A new verification link has been sent to the email address you provided during registration.',
            )
        }}
    </div>

    <form method="post" @submit.prevent="submit" class="space-y-6 text-center">
        <Button :disabled="form.processing" variant="secondary">
            <Spinner v-if="form.processing" />
            {{ $t('Resend verification email') }}
        </Button>

        <TextLink :href="logout()" as="button" class="mx-auto block text-sm">
            {{ $t('Log out') }}
        </TextLink>
    </form>
</template>
