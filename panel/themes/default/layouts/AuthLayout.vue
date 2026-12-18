<script setup lang="ts">
import type { AuthLayoutProps } from '@proxmotion/theme-sdk';
import AuthLayout from '@/layouts/auth/AuthSimpleLayout.vue';

const { title = '', description = '' } = defineProps<AuthLayoutProps>();
</script>

<template>
    <AuthLayout :title="title" :description="description">
        <slot />
    </AuthLayout>
</template>
