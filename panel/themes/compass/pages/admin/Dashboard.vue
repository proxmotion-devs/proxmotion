<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useAppearance,
    useAuth,
    useBranding,
    useDashboard,
    useFormatters,
    useLocale,
    useNavigation,
    usePermissions,
    type DashboardProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<DashboardProps>();
const { serverStats, reload, reloading, show } = useDashboard(props);
const branding = useBranding();
const { formatNumber } = useFormatters();
const { user } = useAuth();
const { manageThemes } = usePermissions();
const menu = useNavigation();
const { locale, availableLocales, pending, error, updateLocale, t } =
    useLocale();
const { appearance, updateAppearance } = useAppearance();
const modes = ['light', 'dark', 'system'] as const;
const labels = { light: 'Light', dark: 'Dark', system: 'System' };
</script>
<template>
    <Head :title="t('Dashboard')" />
    <section class="compass-panel space-y-6" data-compass="dashboard">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ branding.name
                    }}<span v-if="user"> · {{ user.name }}</span>
                </p>
                <h1>{{ t('Dashboard') }}</h1>
            </div>
            <button type="button" :disabled="reloading" @click="reload">
                {{ t('Refresh') }}
            </button>
        </div>
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                :aria-pressed="scope === null"
                @click="show(null, range)"
            >
                {{ t('All') }}
            </button>
            <button
                v-for="node in nodeOptions"
                :key="node.uuid"
                type="button"
                :aria-pressed="scope === node.uuid"
                @click="show(node.uuid, range)"
            >
                {{ node.name }}
            </button>
        </div>
        <div class="compass-metrics">
            <Link
                v-for="item in serverStats"
                :key="item.label"
                :href="item.href"
                >{{ t(item.label)
                }}<strong>{{ formatNumber(item.value) }}</strong></Link
            >
        </div>
        <nav class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="group in menu" :key="group.title">
                <h2 class="mb-1 font-semibold">{{ t(group.title) }}</h2>
                <Link
                    v-for="item in group.items"
                    :key="item.href.url"
                    class="block py-1 text-muted-foreground"
                    :href="item.href"
                    >{{ t(item.title) }}
                    <span v-if="item.badge">{{ t(item.badge) }}</span></Link
                >
            </div>
        </nav>
        <footer class="flex flex-wrap items-center gap-2 border-t pt-4">
            <button
                v-for="lang in availableLocales"
                :key="lang"
                type="button"
                :lang="lang"
                :aria-pressed="lang === locale"
                :disabled="pending"
                @click="updateLocale(lang)"
            >
                {{ lang === 'tr' ? 'Türkçe' : 'English' }}
            </button>
            <button
                v-for="mode in modes"
                :key="mode"
                type="button"
                :aria-pressed="appearance === mode"
                @click="updateAppearance(mode)"
            >
                {{ t(labels[mode]) }}
            </button>
            <span
                v-if="manageThemes"
                class="ml-auto text-xs text-muted-foreground"
                >{{ t('Themes') }} / Compass</span
            >
            <p v-if="error" role="alert">{{ error }}</p>
        </footer>
    </section>
</template>
