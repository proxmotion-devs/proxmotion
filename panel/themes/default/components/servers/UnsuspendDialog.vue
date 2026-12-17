<script setup lang="ts">
import { Play } from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import { Button } from '@/components/ui/button';
import {
    useServerUnsuspend,
    type ServerUnsuspendProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerUnsuspendProps>();
const { open, form, submit } = useServerUnsuspend(props);
</script>

<template>
    <Button
        variant="outline"
        size="sm"
        :disabled="disabled"
        data-test="unsuspend"
        @click="open = true"
    >
        <Play class="h-4 w-4" />
        {{ $t('Unsuspend') }}
    </Button>

    <FormDialog
        v-model:open="open"
        title="Unsuspend the server"
        description="The server is started again and its suspension reason is cleared. The billing system is told through its webhooks, if it has any."
        submit-label="Unsuspend"
        :processing="form.processing"
        @submit="submit"
    />
</template>
