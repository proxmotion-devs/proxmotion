<script setup lang="ts">
import type { Component } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import { Button } from '@/components/ui/button';
import {
    useServerConfirmation,
    type ServerConfirmationProps,
} from '@proxmotion/theme-sdk';
defineOptions({ inheritAttrs: false });
const props = defineProps<
    ServerConfirmationProps & {
        title: string;
        label: string;
        submitLabel: string;
        icon?: Component;
        destructive?: boolean;
    }
>();
const { form, inputId, error, open, openDialog, confirm, canConfirm } =
    useServerConfirmation(props);
</script>
<template>
    <Button
        variant="outline"
        size="sm"
        :class="
            destructive
                ? 'text-destructive hover:bg-destructive/10 hover:text-destructive'
                : undefined
        "
        :disabled="disabled"
        v-bind="$attrs"
        @click="openDialog"
    >
        <component :is="icon" v-if="icon" class="h-4 w-4" />
        {{ $t(label) }}
    </Button>

    <FormDialog
        v-model:open="open"
        :title="title"
        :description="description"
        :submit-label="submitLabel"
        :processing="form.processing"
        :destructive="destructive"
        :submit-disabled="!canConfirm"
        @submit="confirm"
    >
        <HostnameConfirmField
            :id="inputId"
            v-model="form.confirm_hostname"
            :hostname="hostname"
            :error="form.errors.confirm_hostname || error || undefined"
        />
    </FormDialog>
</template>
