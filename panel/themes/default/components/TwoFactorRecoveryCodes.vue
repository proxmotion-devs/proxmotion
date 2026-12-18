<script setup lang="ts">
import { Eye, EyeOff, LockKeyhole, RefreshCw } from '@lucide/vue';
import { nextTick, useTemplateRef } from 'vue';
import AlertError from '@/components/AlertError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';

import { useTwoFactorControls } from '@proxmotion/theme-sdk';
const {
    visible: isRecoveryCodesVisible,
    recoveryCodesList,
    errors,
    action,
    toggleCodes,
    regenerate,
} = useTwoFactorControls();
const recoveryCodeSectionRef = useTemplateRef('recoveryCodeSectionRef');

const toggleRecoveryCodesVisibility = async () => {
    await toggleCodes();

    if (isRecoveryCodesVisible.value) {
        await nextTick();
        recoveryCodeSectionRef.value?.scrollIntoView({ behavior: 'smooth' });
    }
};
</script>

<template>
    <Card class="w-full">
        <CardHeader>
            <CardTitle class="flex gap-3">
                <LockKeyhole class="size-4" />{{ $t('2FA recovery codes') }}
            </CardTitle>
            <CardDescription>
                {{
                    $t(
                        'Recovery codes let you regain access if you lose your 2FA device. Store them in a secure password manager.',
                    )
                }}
            </CardDescription>
        </CardHeader>
        <CardContent>
            <div
                class="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between"
            >
                <Button @click="toggleRecoveryCodesVisibility" class="w-fit">
                    <component
                        :is="isRecoveryCodesVisible ? EyeOff : Eye"
                        class="size-4"
                    />
                    {{
                        $t(
                            isRecoveryCodesVisible
                                ? 'Hide recovery codes'
                                : 'View recovery codes',
                        )
                    }}
                </Button>

                <form
                    v-if="isRecoveryCodesVisible && recoveryCodesList.length"
                    @submit.prevent="regenerate"
                >
                    <Button
                        variant="secondary"
                        type="submit"
                        :disabled="action.processing"
                    >
                        <RefreshCw /> {{ $t('Regenerate codes') }}
                    </Button>
                </form>
            </div>
            <div
                :class="[
                    'relative overflow-hidden transition-all duration-300',
                    isRecoveryCodesVisible
                        ? 'h-auto opacity-100'
                        : 'h-0 opacity-0',
                ]"
            >
                <div v-if="errors?.length" class="mt-6">
                    <AlertError :errors="errors" />
                </div>
                <div v-else class="mt-3 space-y-3">
                    <div
                        ref="recoveryCodeSectionRef"
                        class="grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm"
                    >
                        <div v-if="!recoveryCodesList.length" class="space-y-2">
                            <div
                                v-for="n in 8"
                                :key="n"
                                class="h-4 animate-pulse rounded bg-muted-foreground/20"
                            ></div>
                        </div>
                        <div
                            v-else
                            v-for="(code, index) in recoveryCodesList"
                            :key="index"
                        >
                            {{ code }}
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground select-none">
                        {{
                            $t(
                                'Each recovery code can be used once to access your account and will be removed after use. If you need more, use "Regenerate codes" above.',
                            )
                        }}
                    </p>
                </div>
            </div>
        </CardContent>
    </Card>
</template>
