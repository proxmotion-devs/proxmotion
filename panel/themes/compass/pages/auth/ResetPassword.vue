<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    useResetPassword,
    type ResetPasswordProps as Props,
} from '@proxmotion/theme-sdk';

const props = defineProps<Props>();
const { form, submit } = useResetPassword(props);
</script>
<template>
    <Head :title="$t('Reset password')" />
    <section>
        <h1>{{ $t('Reset password') }}</h1>

        <form method="post" @submit.prevent="submit">
            <p>{{ email }} · {{ passwordRules }}</p>
            <label
                >{{ $t('Password')
                }}<input
                    type="password"
                    autocomplete="new-password"
                    required
                    v-model="form.password"
            /></label>

            <label
                >{{ $t('Confirm password')
                }}<input
                    type="password"
                    autocomplete="new-password"
                    required
                    v-model="form.password_confirmation"
            /></label>

            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button :disabled="form.processing">
                {{ $t('Reset password') }}
            </button>
        </form>
    </section>
</template>
