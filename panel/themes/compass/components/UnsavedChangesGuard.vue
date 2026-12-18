<script setup lang="ts">
import { ref, watch } from 'vue';
import { useUnsavedChangesGuard } from '@proxmotion/theme-sdk';
const { open, cancel, leave } = useUnsavedChangesGuard();
const dialog = ref<HTMLDialogElement>();
watch(
    open,
    (value) => {
        if (value) dialog.value?.showModal();
        else dialog.value?.close();
    },
    { flush: 'post' },
);
</script>
<template>
    <dialog
        ref="dialog"
        @cancel.prevent="cancel"
        :aria-label="$t('Leave without saving?')"
    >
        <p>
            {{
                $t(
                    'The changes on this page are not saved yet. They are lost when you leave it.',
                )
            }}
        </p>
        <button autofocus @click="cancel">{{ $t('Cancel') }}</button
        ><button @click="leave">{{ $t('Leave without saving') }}</button>
    </dialog>
</template>
