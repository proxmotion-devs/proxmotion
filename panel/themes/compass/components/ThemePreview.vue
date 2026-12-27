<script setup lang="ts">
defineProps<{
    theme: { key: string; name: string; preview?: string | null };
}>();
</script>

<template>
    <img
        v-if="theme.preview"
        :src="theme.preview"
        loading="lazy"
        alt=""
        class="aspect-video w-full object-cover"
    />
    <div
        v-else
        aria-hidden="true"
        class="grid aspect-video grid-cols-[1fr_2fr] gap-1 bg-muted p-2"
    >
        <div class="rounded bg-muted-foreground/20"></div>
        <div class="rounded border bg-background"></div>
    </div>
</template>
