<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useConfirmPassword } from '@proxmotion/theme-sdk';
import { usePasskeyChallenge } from '@proxmotion/theme-sdk';
defineProps<{ hasPasskeys?: boolean }>();
const { verify, isSupported, isLoading, error } =
    usePasskeyChallenge('confirm');

const { form, submit } = useConfirmPassword();
</script>
<template>
    <Head :title="$t('Confirm password')" />
    <section>
        <h1>{{ $t('Confirm password') }}</h1>
        <button
            v-if="hasPasskeys && isSupported"
            @click="verify"
            :disabled="isLoading || form.processing"
        >
            {{ $t('Confirm with passkey') }}
        </button>
        <p v-if="error" role="alert">{{ error }}</p>

        <form method="post" @submit.prevent="submit">
            <label
                >{{ $t('Password')
                }}<input
                    type="password"
                    autocomplete="current-password"
                    required
                    v-model="form.password"
            /></label>

            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button :disabled="form.processing">
                {{ $t('Confirm password') }}
            </button>
        </form>
    </section>
</template>
