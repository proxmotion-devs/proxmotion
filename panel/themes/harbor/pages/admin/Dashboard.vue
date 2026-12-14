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
        <div class="harbor-strip">
            <span
                >{{ $t('Servers') }}
                <strong>{{ scopedServers.total }}</strong></span
            >
            <span
                >{{ $t('Nodes') }}
                <strong
                    >{{ live.totals.nodes_online }} /
                    {{ live.totals.nodes }}</strong
                ></span
            >
        </div>
        <Content v-bind="$props" />
    </section>
</template>
