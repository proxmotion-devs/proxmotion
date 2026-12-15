<script setup lang="ts">
import { useLocale } from '@proxmotion/theme-sdk';
import { Languages } from '@lucide/vue';
// Language names are always shown in their own language.
const names: Record<string, string> = {
    en: 'English',
    tr: 'Türkçe',
};

const {
    locale: current,
    availableLocales,
    pending,
    error,
    updateLocale,
} = useLocale();
</script>

<template>
    <div
        class="inline-flex items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800"
        role="group"
        :aria-label="$t('Language')"
    >
        <Languages class="mx-1.5 h-4 w-4 text-neutral-500" />
        <button
            v-for="locale in availableLocales"
            :key="locale"
            type="button"
            :lang="locale"
            :aria-pressed="current === locale"
            :disabled="pending"
            @click="updateLocale(locale)"
            :class="[
                'rounded-md px-3 py-1 text-sm transition-colors',
                current === locale
                    ? 'bg-white shadow-xs dark:bg-neutral-700 dark:text-neutral-100'
                    : 'text-neutral-500 hover:bg-neutral-200/60 hover:text-black dark:text-neutral-400 dark:hover:bg-neutral-700/60',
            ]"
        >
            {{ names[locale] ?? locale }}
        </button>
        <span v-if="error" role="alert" class="text-sm text-destructive">{{
            error
        }}</span>
    </div>
</template>
