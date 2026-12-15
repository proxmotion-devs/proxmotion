<script setup lang="ts">
import Content from '@default/pages/admin/servers/Show.vue';
import type { ServerDetailsProps } from '@proxmotion/theme-sdk';

withDefaults(defineProps<ServerDetailsProps>(), { agent: undefined });
</script>

<template>
    <section class="harbor-show">
        <Content v-bind="$props" />
    </section>
</template>
