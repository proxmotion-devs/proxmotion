<script setup lang="ts">
import { useOsIcon, type OsIconData } from '@proxmotion/theme-sdk';

const props = defineProps<{ icon?: OsIconData | null }>();
const { src, onError } = useOsIcon(() => props.icon);
</script>

<template>
    <img
        v-if="src"
        :src="src"
        alt=""
        width="24"
        height="24"
        referrerpolicy="no-referrer"
        @error="onError"
    />
    <span v-else aria-hidden="true">▢</span>
</template>
