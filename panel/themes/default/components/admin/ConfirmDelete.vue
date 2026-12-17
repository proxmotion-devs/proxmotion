<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import type { RouteDefinition } from '@/wayfinder';
import DeletePrompt from './DeletePrompt.vue';
const props = defineProps<{
    /** Wayfinder route of the DELETE endpoint. */
    action: RouteDefinition<'delete'>;
    /** Name of the thing being deleted, shown in the question. */
    name: string;
    description?: string;
    /** Placeholders of the description key, e.g. `{ count }`. */
    descriptionParams?: Record<string, string>;
    /** Show "Delete" next to the icon (for page headers). */
    withLabel?: boolean;
}>();

function submit(finish: () => void) {
    router.visit(props.action, { preserveScroll: true, onFinish: finish });
}
</script>
<template>
    <DeletePrompt
        :name="name"
        :description="description"
        :description-params="descriptionParams"
        :with-label="withLabel"
        :submit="submit"
    />
</template>
