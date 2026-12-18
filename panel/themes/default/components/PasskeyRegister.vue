<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

import { usePasskeyRegistration } from '@proxmotion/theme-sdk';
const props = defineProps<{ canManagePasskeys: boolean }>();
const {
    name,
    showForm,
    isLoading,
    error,
    isSupported,
    handleSubmit,
    handleCancel,
} = usePasskeyRegistration(props);
</script>

<template>
    <div v-if="!isSupported" class="text-sm text-muted-foreground">
        {{ $t('Passkeys are not supported in this browser.') }}
    </div>

    <Button v-else-if="!showForm" variant="outline" @click="showForm = true">
        {{ $t('Add passkey') }}
    </Button>

    <form
        v-else
        @submit="handleSubmit"
        class="space-y-4 rounded-lg border border-border bg-muted/50 p-4"
    >
        <div class="grid gap-2">
            <Label for="passkey-name">{{ $t('Passkey name') }}</Label>
            <Input
                id="passkey-name"
                type="text"
                v-model="name"
                :placeholder="$t('e.g., MacBook Pro, iPhone')"
                class="mt-1 block w-full border-foreground/20"
                v-focus
            />
            <p class="text-xs text-muted-foreground">
                {{ $t('A name helps you identify this passkey later.') }}
            </p>
        </div>

        <InputError v-if="error" :message="error" />

        <div class="flex gap-2">
            <Button type="submit" :disabled="isLoading || !name.trim()">
                {{ $t(isLoading ? 'Registering...' : 'Register passkey') }}
            </Button>
            <Button type="button" variant="ghost" @click="handleCancel">
                {{ $t('Cancel') }}
            </Button>
        </div>
    </form>
</template>
