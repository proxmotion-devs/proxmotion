<script setup lang="ts">
import { Palette } from '@lucide/vue';

/** A theme's own picture, else a drawing of the bundled ones. */
defineProps<{
    theme: { key: string; name: string; preview?: string | null };
}>();

const drawings: Record<string, { frame: string; menu: string; bar: string }> = {
    default: { frame: 'bg-muted', menu: 'bg-sidebar', bar: '' },
    harbor: {
        frame: 'bg-teal-100 dark:bg-teal-950',
        menu: 'bg-teal-900 text-white',
        bar: 'bg-teal-700',
    },
    compass: {
        frame: 'bg-indigo-100 dark:bg-indigo-950',
        menu: 'bg-background',
        bar: 'bg-indigo-500',
    },
};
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
        v-else-if="drawings[theme.key]"
        aria-hidden="true"
        class="flex aspect-video items-end justify-center overflow-hidden px-5 pt-5"
        :class="drawings[theme.key].frame"
    >
        <div
            class="flex h-full w-full overflow-hidden rounded-t-md border bg-background shadow-md"
        >
            <div
                class="w-1/4 space-y-2 border-r p-2"
                :class="drawings[theme.key].menu"
            >
                <div
                    v-for="i in 5"
                    :key="i"
                    class="h-1 rounded bg-current opacity-25"
                />
            </div>
            <div class="flex-1 space-y-2 p-3">
                <div class="h-1.5 w-1/3 rounded bg-foreground/70" />
                <div
                    v-if="drawings[theme.key].bar"
                    class="h-1/5 rounded"
                    :class="drawings[theme.key].bar"
                />
                <div class="grid grid-cols-3 gap-2">
                    <div
                        v-for="i in 3"
                        :key="i"
                        class="h-6 rounded border bg-muted"
                    />
                </div>
            </div>
        </div>
    </div>
    <div
        v-else
        aria-hidden="true"
        class="grid aspect-video place-items-center bg-muted text-muted-foreground"
    >
        <Palette class="size-8" />
    </div>
</template>
