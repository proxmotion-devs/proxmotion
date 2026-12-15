<script setup lang="ts">
import { dashboard } from '@/routes/admin';
import Content from '@default/pages/admin/Dashboard.vue';
import type { DashboardProps } from '@proxmotion/theme-sdk';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin', href: dashboard() }] },
});
defineProps<DashboardProps>();
</script>

<template>
    <section class="harbor-dashboard">
        <Content v-bind="$props" />
    </section>
</template>
