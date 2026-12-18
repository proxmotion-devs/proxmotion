<script setup lang="ts">
import { Pause } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    useServerSuspend,
    type ServerSuspendProps,
} from '@proxmotion/theme-sdk';
const props = withDefaults(defineProps<ServerSuspendProps>(), {
    trigger: true,
});
const open = defineModel<boolean>('open', { default: false });
const { form, openDialog, submit, description } = useServerSuspend(props, open);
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
