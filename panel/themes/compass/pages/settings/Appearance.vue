<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useAppearance,
    useLocale,
    useThemeChoice,
    type AppearanceProps,
} from '@proxmotion/theme-sdk';
import ThemePreview from '../../components/ThemePreview.vue';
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
const props = defineProps<AppearanceProps>();
const theme = useThemeChoice(props);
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
        <h2>{{ $t('Theme') }}</h2>
        <button
            :aria-pressed="theme.selected.value === null"
            :disabled="theme.pending.value || theme.locked.value"
            @click="theme.choose(null)"
        >
            {{ $t('Same as the panel') }}
        </button>
        <button
            v-for="item in theme.choices.value"
            :key="item.key"
            :aria-pressed="theme.selected.value === item.key"
            :disabled="theme.pending.value || theme.locked.value"
            @click="theme.choose(item.key)"
        >
            <span class="block w-28 overflow-hidden rounded">
                <ThemePreview :theme="item" />
            </span>
            {{ item.name }}
        </button>
        <Link v-if="manageThemes" :href="screenLinks.themes()">
            {{ $t('Manage panel themes') }}
        </Link>
    </section>
</template>
