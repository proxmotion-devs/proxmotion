<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useVerifyEmail,
    type VerifyEmailProps as Props,
} from '@proxmotion/theme-sdk';

defineProps<Props>();
const { form, submit, logout } = useVerifyEmail();
</script>
<template>
    <Head :title="$t('Email verification')" />
    <section>
        <h1>{{ $t('Email verification') }}</h1>

        <p role="status" v-if="status === 'verification-link-sent'">
            {{
                $t(
                    'A new verification link has been sent to the email address you provided during registration.',
                )
            }}
        </p>
        <form method="post" @submit.prevent="submit">
            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button :disabled="form.processing">
                {{ $t('Resend verification email') }}
            </button>
        </form>
        <Link as="button" :href="logout()">{{ $t('Log out') }}</Link>
    </section>
</template>
