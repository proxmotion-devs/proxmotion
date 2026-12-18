<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useForgotPassword,
    type ForgotPasswordProps as Props,
} from '@proxmotion/theme-sdk';

defineProps<Props>();
const { form, submit, login } = useForgotPassword();
</script>
<template>
    <Head :title="$t('Forgot password')" />
    <section>
        <h1>{{ $t('Forgot password') }}</h1>

        <p role="status" v-if="status">{{ status }}</p>

        <form method="post" @submit.prevent="submit">
            <label
                >{{ $t('Email address')
                }}<input
                    v-model="form.email"
                    autocomplete="email"
                    type="email"
                    required
            /></label>

            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button :disabled="form.processing">
                {{ $t('Email password reset link') }}
            </button>
        </form>
        <Link :href="login()">{{ $t('log in') }}</Link>
    </section>
</template>
