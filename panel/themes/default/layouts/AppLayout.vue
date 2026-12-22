<script setup lang="ts">
import MaintenanceBanner from '@/components/admin/MaintenanceBanner.vue';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { AppLayoutProps } from '@proxmotion/theme-sdk';

const { breadcrumbs = [] } = defineProps<AppLayoutProps>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <MaintenanceBanner />
        <slot />
    </AppLayout>
</template>
