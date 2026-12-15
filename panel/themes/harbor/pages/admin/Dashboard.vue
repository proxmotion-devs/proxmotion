<script setup lang="ts">
import { dashboard } from '@/routes/admin';
import Content from '@default/pages/admin/Dashboard.vue';
import type { Props } from '@/screens/admin/Dashboard';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin', href: dashboard() }] },
});
defineProps<Props>();
</script>

<template>
    <section class="harbor-dashboard">
        <Content v-bind="$props" />
    </section>
</template>
