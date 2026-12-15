<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { actionErrors } from '@/lib/actionErrors';
import { useTypedConfirmation } from '@/composables/useTypedConfirmation';
import { ref, toRef, useId } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import { Button } from '@/components/ui/button';
import type { RouteDefinition } from '@/wayfinder';

// The trigger button takes attributes such as data-test; the dialog does not.
defineOptions({ inheritAttrs: false });

/**
 * Confirms an action that cannot be undone by typing the server's hostname
 * (AGENTS.md §7.8): the button stays disabled until it matches, and the
 * server checks `confirm_hostname` again. Title, description and labels are
 * English keys, translated here.
 */
const props = defineProps<{
    action: RouteDefinition<'post'> | RouteDefinition<'delete'>;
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

const form = useForm({ confirm_hostname: '' });
const inputId = `confirm-hostname-${useId()}`;

const error = ref<string | null>(null);
const { open, choose, confirm, canConfirm, cancel } = useTypedConfirmation(
    () =>
        props.disabled
            ? null
            : {
                  action: props.action.method,
                  targets: [{ id: props.action.url, name: props.hostname }],
                  phrase: props.hostname,
                  warning: props.description,
              },
    toRef(form, 'confirm_hostname'),
    () => form.processing,
    'hostname',
    () => {
        const feedback = actionErrors((message) => {
            error.value = message;
        });
        form.submit(props.action, {
            preserveScroll: true,
            ...feedback,
            onStart: () => {
                error.value = null;
            },
            onSuccess: (page) => {
                feedback.onFlash(page.flash ?? {});
                if (!error.value) cancel();
            },
        });
    },
);
function openDialog() {
    if (form.processing || open.value) return;
    form.clearErrors();
    error.value = null;
    choose();
}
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
