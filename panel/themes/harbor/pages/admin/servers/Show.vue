<script setup lang="ts">
import Content from '@default/pages/admin/servers/Show.vue';
import type { Props } from '@/screens/admin/servers/Show';

withDefaults(defineProps<Props>(), { agent: undefined });
</script>

<template>
    <section class="harbor-show">
        <Content v-bind="$props" />
    </section>
</template>
