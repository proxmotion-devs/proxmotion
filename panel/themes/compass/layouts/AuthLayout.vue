<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    useLayoutLinks,
    useLocale,
    useBranding,
    type AuthLayoutProps,
} from '@proxmotion/theme-sdk';
defineProps<AuthLayoutProps>();
const { home } = useLayoutLinks();
const branding = useBranding();
const { locale, availableLocales, pending, updateLocale, error, t } =
    useLocale();
</script>
<template>
    <main>
        <header>
            <Link :href="home">{{ branding.name }}</Link>
            <div role="group" :aria-label="t('Language')">
                <button
                    type="button"
                    v-for="language in availableLocales"
                    :key="language"
                    :lang="language"
                    :aria-pressed="locale === language"
                    :disabled="pending"
                    @click="updateLocale(language)"
                >
                    {{
                        language === 'tr'
                            ? 'Türkçe'
                            : language === 'en'
                              ? 'English'
                              : language
                    }}
                </button>
            </div>
        </header>
        <p v-if="error" role="alert">{{ error }}</p>
        <h1 v-if="title">{{ t(title) }}</h1>
        <p v-if="description">{{ t(description) }}</p>
        <slot />
    </main>
</template>
<style scoped>
main {
    max-width: 32rem;
    margin: 6vh auto;
    padding: 1rem;
    overflow-wrap: anywhere;
}
header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 1rem;
}
button {
    padding: 0.5rem;
}
button[aria-pressed='true'] {
    text-decoration: underline;
}
</style>
