<script setup lang="ts">
import { useLayoutLinks } from '@proxmotion/theme-sdk';
import { SidebarProvider } from '@/components/ui/sidebar';
import type { AppVariant } from '@proxmotion/theme-sdk';

type Props = {
    variant?: AppVariant;
};

withDefaults(defineProps<Props>(), {
    variant: 'sidebar',
});

const { sidebarOpen: isOpen } = useLayoutLinks();
</script>

<template>
    <div v-if="variant === 'header'" class="flex min-h-screen w-full flex-col">
        <slot />
    </div>
    <SidebarProvider v-else :default-open="isOpen">
        <slot />
    </SidebarProvider>
</template>
