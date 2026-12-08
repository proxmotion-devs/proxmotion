<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Pause } from '@lucide/vue';
import { computed, watch } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { RouteDefinition } from '@/wayfinder';

/**
 * Suspend a server with an optional reason, shown on its page until it is
 * unsuspended. A server the panel suspended itself (docs/adr/0039) stays
 * suspended, and the suspension becomes the administrator's.
 */
const props = withDefaults(
    defineProps<{
        action: RouteDefinition<'post'>;
        takeOver?: boolean;
        /** The panel's suspend mode pauses servers instead of shutting them down (docs/adr/0058). */
        paused?: boolean;
        disabled?: boolean;
        /** Without its own button: opened from elsewhere (the power menu) through v-model:open. */
        trigger?: boolean;
    }>(),
    { takeOver: false, paused: false, disabled: false, trigger: true },
);

const open = defineModel<boolean>('open', { default: false });
const form = useForm({ reason: '' });

const openDialog = () => {
    open.value = true;
};

// A fresh form each time it opens, whichever button opened it.
watch(open, (value) => {
    if (value) {
        form.clearErrors();
        form.reset();
    }
});

const submit = () =>
    form.submit(props.action, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });

const description = computed(() =>
    props.takeOver
        ? 'The panel suspended this server itself. It then stays suspended until you or the billing system unsuspend it.'
        : props.paused
          ? 'The server is paused with its memory kept and continues where it stopped when it is unsuspended. Its disks and IP addresses are kept.'
          : 'The server is shut down (cleanly first, its power cut after the shutdown timeout) and stays off until it is unsuspended. Its disks and IP addresses are kept.',
);
</script>

<template>
    <Button
        v-if="trigger"
        variant="outline"
        size="sm"
        :disabled="disabled"
        data-test="suspend"
        @click="openDialog"
    >
        <Pause class="h-4 w-4" />
        {{ takeOver ? $t('Keep suspended') : $t('Suspend') }}
    </Button>

    <FormDialog
        v-model:open="open"
        :title="takeOver ? 'Keep the server suspended' : 'Suspend the server'"
        :description="description"
        :submit-label="takeOver ? 'Keep suspended' : 'Suspend'"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField
            label="Reason (optional)"
            for="suspension_reason"
            hint="Shown on the server page until it is unsuspended."
            :error="form.errors.reason"
        >
            <Input
                id="suspension_reason"
                v-model="form.reason"
                maxlength="255"
                autocomplete="off"
            />
        </FormField>
    </FormDialog>
</template>
