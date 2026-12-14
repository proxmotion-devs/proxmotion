<script setup lang="ts">
import Content from '@default/pages/admin/servers/Show.vue';
import type { Props } from '@/screens/admin/servers/Show';

withDefaults(defineProps<Props>(), { agent: undefined });
</script>

<template>
    <section class="harbor-show">
        <div class="harbor-strip">
            <span>{{ server.hostname }}</span>
            <span
                >{{ $t('ID') }} <strong>{{ server.vmid }}</strong></span
            >
        </div>
        <Content v-bind="$props" />
    </section>
</template>
