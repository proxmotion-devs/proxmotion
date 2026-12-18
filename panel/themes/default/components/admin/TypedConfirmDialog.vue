<script setup lang="ts">
import FormDialog from '@/components/admin/FormDialog.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import { Button } from '@/components/ui/button';

// The trigger button takes attributes such as data-test; the dialog does not.
import { useServerConfirmation } from '@proxmotion/theme-sdk';
import type { Component } from 'vue';
defineOptions({ inheritAttrs: false });

/**
 * Confirms an action that cannot be undone by typing the server's hostname
 * (AGENTS.md §7.8): the button stays disabled until it matches, and the
 * server checks `confirm_hostname` again. Title, description and labels are
 * English keys, translated here.
 */
const props = defineProps<{
    server: string;
    operation: 'terminate' | 'rebuild' | 'trial-reset';
    hostname: string;
    title: string;
    description: string;
    /** Text of the button that opens the dialog. */
    label: string;
    submitLabel: string;
    icon?: Component;
    disabled?: boolean;
    /** Red trigger and submit button, for deleting. */
    destructive?: boolean;
}>();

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
