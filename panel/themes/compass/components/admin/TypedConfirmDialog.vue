<script setup lang="ts">
import { ref, watch } from 'vue';
import {
    useServerConfirmation,
    type ServerConfirmationProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<
    ServerConfirmationProps & {
        title: string;
        label: string;
        submitLabel: string;
    }
>();
const {
    open,
    openDialog,
    form,
    inputId,
    canWriteOff,
    confirm,
    cancel,
    canConfirm,
    error,
} = useServerConfirmation(props);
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
    <button
        type="button"
        :disabled="disabled || form.processing"
        @click="openDialog"
    >
        {{ $t(label) }}
    </button>
    <dialog ref="dialog" :aria-label="$t(title)" @cancel.prevent="cancel">
        <form @submit.prevent="confirm">
            <h2>{{ $t(title) }}</h2>
            <p>{{ $t(description) }}</p>
            <label v-if="canWriteOff"
                ><input type="checkbox" v-model="form.node_gone" />{{
                    $t(
                        'It is gone for good: delete the server from the panel only',
                    )
                }}
                ·
                {{
                    $t(
                        'Its node cannot be reached. Tick this only if the machine will never run again: its IP addresses become free for other servers, and backups on it are lost.',
                    )
                }}</label
            >
            <label :for="inputId"
                >{{ $t('Hostname') }} · <strong>{{ hostname }}</strong></label
            >
            <input
                :id="inputId"
                autofocus
                autocomplete="off"
                :disabled="form.processing"
                v-model="form.confirm_hostname"
            />
            <p role="alert" v-if="form.errors.confirm_hostname || error">
                {{ form.errors.confirm_hostname || error }}
            </p>
            <button type="button" :disabled="form.processing" @click="cancel">
                {{ $t('Cancel') }}
            </button>
            <button :disabled="!canConfirm">{{ $t(submitLabel) }}</button>
        </form>
    </dialog>
</template>
