<script setup lang="ts">
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { AppLayoutProps } from '@proxmotion/theme-sdk';

const { breadcrumbs = [] } = defineProps<AppLayoutProps>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <slot />
    </AppLayout>
</template>
