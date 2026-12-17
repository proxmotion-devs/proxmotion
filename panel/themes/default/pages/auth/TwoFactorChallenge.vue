<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';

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
    <Head title="Two-factor authentication" />

    <div class="space-y-6">
        <template v-if="!showRecoveryInput">
            <form method="post" @submit.prevent="submit" class="space-y-4">
                <input type="hidden" name="code" :value="form.code" />
                <div
                    class="flex flex-col items-center justify-center space-y-3 text-center"
                >
                    <div class="flex w-full items-center justify-center">
                        <InputOTP
                            id="otp"
                            v-model="form.code"
                            :maxlength="6"
                            :disabled="form.processing"
                            autofocus
                        >
                            <InputOTPGroup>
                                <InputOTPSlot
                                    v-for="index in 6"
                                    :key="index"
                                    :index="index - 1"
                                />
                            </InputOTPGroup>
                        </InputOTP>
                    </div>
                    <InputError :message="form.errors.code" />
                </div>
                <Button
                    type="submit"
                    class="w-full"
                    :disabled="form.processing"
                    >{{ $t('Continue') }}</Button
                >
                <div class="text-center text-sm text-muted-foreground">
                    <span>{{ $t('or you can') }} </span>
                    <button
                        type="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                        @click="toggleRecoveryMode"
                    >
                        {{ $t(authConfigContent.buttonText) }}
                    </button>
                </div>
            </form>
        </template>

        <template v-else>
            <form method="post" @submit.prevent="submit" class="space-y-4">
                <Input
                    name="recovery_code"
                    v-model="form.recovery_code"
                    type="text"
                    :placeholder="$t('Enter recovery code')"
                    v-focus
                    required
                />
                <InputError :message="form.errors.recovery_code" />
                <Button
                    type="submit"
                    class="w-full"
                    :disabled="form.processing"
                    >{{ $t('Continue') }}</Button
                >

                <div class="text-center text-sm text-muted-foreground">
                    <span>{{ $t('or you can') }} </span>
                    <button
                        type="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                        @click="toggleRecoveryMode"
                    >
                        {{ $t(authConfigContent.buttonText) }}
                    </button>
                </div>
            </form>
        </template>
    </div>
</template>
