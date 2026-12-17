<script setup lang="ts">
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import { useUnsavedChangesGuard } from '@proxmotion/theme-sdk';
const { open, leave, cancel } = useUnsavedChangesGuard();
</script>

<template>
    <ConfirmDialog
        :open="open"
        @update:open="
            (value) => {
                if (!value) cancel();
            }
        "
        title="Leave without saving?"
        :description="
            $t(
                'The changes on this page are not saved yet. They are lost when you leave it.',
            )
        "
        confirm-label="Leave without saving"
        destructive
        @confirm="leave"
    />
</template>
