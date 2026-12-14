<script setup lang="ts">
import Heading from '@default/components/Heading.vue';
import type { Props } from '@default/components/Heading.vue';

defineProps<Props>();
</script>

<template>
    <Heading class="harbor-heading" v-bind="$props" />
</template>
