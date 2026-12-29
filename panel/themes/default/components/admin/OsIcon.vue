<script setup lang="ts">
import { AppWindow } from '@lucide/vue';
import { useOsIcon, type OsIconData } from '@proxmotion/theme-sdk';

/**
 * The icon of an operating system or OS template (docs/adr/0114). Always
 * next to its name, so it says nothing to screen readers.
 */
const props = defineProps<{ icon?: OsIconData | null }>();
const { src, onError } = useOsIcon(() => props.icon);
</script>

<template>
    <img
        v-if="src"
        :src="src"
        alt=""
        referrerpolicy="no-referrer"
        class="size-5 shrink-0 rounded-sm object-contain"
        data-test="os-icon"
        @error="onError"
    />
    <AppWindow
        v-else
        aria-hidden="true"
        class="size-5 shrink-0 text-muted-foreground"
        data-test="os-icon-generic"
    />
</template>
