<script setup lang="ts">
import {
    useWebhookEditor,
    type WebhookEditorProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<WebhookEditorProps>();
const open = defineModel<boolean>('open', { required: true });
const { form, submit } = useWebhookEditor(props, open);
</script>
<template>
    <form v-if="open" @submit.prevent="submit">
        <label>URL<input type="url" required v-model="form.url" /></label>
        <label v-for="event in events" :key="event.value"
            ><input
                v-model="form.events"
                type="checkbox"
                :value="event.value"
            />{{ $t(event.label) }}</label
        >
        <label
            ><input v-model="form.active" type="checkbox" />{{
                $t('Active')
            }}</label
        >
        <p role="alert" v-for="error in form.errors" :key="error">
            {{ error }}
        </p>
        <button :disabled="form.processing">{{ $t('Save') }}</button
        ><button type="button" @click="open = false">{{ $t('Cancel') }}</button>
    </form>
</template>
