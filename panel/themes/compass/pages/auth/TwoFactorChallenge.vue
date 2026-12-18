<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useTwoFactorChallenge } from '@proxmotion/theme-sdk';

const {
    form,
    submit,
    showRecoveryInput,
    authConfigContent,
    toggleRecoveryMode,
} = useTwoFactorChallenge();
</script>
<template>
    <Head :title="$t('Continue')" />
    <section>
        <h1>{{ $t(authConfigContent.title) }}</h1>

        <form method="post" @submit.prevent="submit">
            <p>{{ $t(authConfigContent.description) }}</p>
            <label v-if="showRecoveryInput"
                >{{ $t('Recovery code')
                }}<input
                    required
                    autocomplete="off"
                    v-model="form.recovery_code" /></label
            ><label v-else
                >{{ $t('Authentication code')
                }}<input
                    v-model="form.code"
                    required
                    autocomplete="one-time-code"
                    inputmode="numeric"
                    pattern="[0-9]{6}" /></label
            ><button
                type="button"
                :disabled="form.processing"
                @click="toggleRecoveryMode"
            >
                {{ $t(authConfigContent.buttonText) }}
            </button>
            <p role="alert" v-for="message in form.errors" :key="message">
                {{ message }}
            </p>
            <button :disabled="form.processing">{{ $t('Continue') }}</button>
        </form>
    </section>
</template>
