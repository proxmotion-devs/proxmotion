<script setup lang="ts">
import { useId } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import HostnameConfirmField from '@/components/admin/HostnameConfirmField.vue';
import type { DraftConfirmation } from '@proxmotion/theme-sdk';
const props = defineProps<{ form: DraftConfirmation }>();
const open = defineModel<boolean>('open', { required: true });
const inputId = 'draft-run-hostname-' + useId();
const submit = () =>
    props.form.submit(() => {
        open.value = false;
    });
</script>

<template>
    <FormDialog
        v-model:open="open"
        title="Run the draft on this server?"
        description="This is not a test server. The draft has not been published yet and runs on it as root, or as SYSTEM on Windows. Try drafts on a test server first."
        submit-label="Run draft"
        :processing="form.processing"
        :submit-disabled="!form.matches"
        destructive
        @submit="submit"
    >
        <HostnameConfirmField
            :id="inputId"
            v-model="form.confirm_hostname"
            :hostname="form.hostname"
            :error="form.error"
        />
    </FormDialog>
</template>
