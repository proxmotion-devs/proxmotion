<script setup lang="ts">
import AntiSpoofingPrompt from './AntiSpoofingPrompt.vue';
import {
    useServerAntiSpoofing,
    type ServerAntiSpoofingProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerAntiSpoofingProps>();
const { submit } = useServerAntiSpoofing(props);
</script>
<template>
    <AntiSpoofingPrompt
        :addresses="addresses"
        :disabled="disabled"
        :submit="submit"
    />
</template>
