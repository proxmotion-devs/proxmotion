<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { screenLinks, useAppearance, useLocale } from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Appearance settings',
                href: screenLinks.appearanceSettings(),
            },
        ],
    },
});
const { locale, availableLocales, updateLocale, pending, error } = useLocale();
const { appearance, updateAppearance } = useAppearance();
const modes = { light: 'Light', dark: 'Dark', system: 'System' } as const;
</script>
<template>
    <section class="compass-panel space-y-4" data-compass="settings/Appearance">
        <Head title="Appearance settings" />
        <h1>{{ $t('Appearance settings') }}</h1>
        <button
            v-for="(label, mode) in modes"
            :key="mode"
            :aria-pressed="mode === appearance"
            @click="updateAppearance(mode)"
        >
            {{ $t(label) }}
        </button>
        <h2>{{ $t('Language') }}</h2>
        <button
            v-for="lang in availableLocales"
            :key="lang"
            :lang="lang"
            :disabled="pending"
            :aria-pressed="lang === locale"
            @click="updateLocale(lang)"
        >
            {{ lang === 'tr' ? 'Türkçe' : 'English' }}
        </button>
        <p role="alert" v-if="error">{{ error }}</p>
    </section>
</template>
