<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useLogin, type LoginProps as Props } from '@proxmotion/theme-sdk';
import { usePasskeyChallenge } from '@proxmotion/theme-sdk';
const { verify, isSupported, isLoading, error } = usePasskeyChallenge('login');
const props = defineProps<Props>();
const { form, submit, resetPassword, loginForm } = useLogin(props);
</script>
<template>
    <Head :title="$t('Log in')" />
    <section>
        <h1>{{ $t('Log in') }}</h1>
        <button
            v-if="isSupported"
            @click="verify"
            :disabled="isLoading || form.processing"
        >
            {{ $t('Sign in with a passkey') }}
        </button>
        <p v-if="error" role="alert">{{ error }}</p>
        <p role="status" v-if="status">{{ status }}</p>

        <form v-bind="loginForm" @submit.prevent="submit">
            <label
                >{{ $t('Email address')
                }}<input
                    v-model="form.email"
                    autocomplete="email"
                    name="email"
                    type="email"
                    required
            /></label>

            <label
                >{{ $t('Password')
                }}<input
                    name="password"
                    type="password"
                    autocomplete="current-password"
                    required
                    v-model="form.password"
            /></label>
            <label
                ><input type="checkbox" v-model="form.remember" />{{
                    $t('Remember me')
                }}</label
            ><Link v-if="canResetPassword" :href="resetPassword()!">{{
                $t('Forgot password?')
            }}</Link>

            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button data-test="login-button" :disabled="form.processing">
                {{ $t('Log in') }}
            </button>
        </form>
    </section>
</template>
