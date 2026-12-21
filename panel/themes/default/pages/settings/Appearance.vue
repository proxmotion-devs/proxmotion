<script setup lang="ts">
import {
    screenLinks,
    useThemeChoice,
    type AppearanceProps,
} from '@proxmotion/theme-sdk';
import { Head } from '@inertiajs/vue3';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import Heading from '@/components/Heading.vue';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';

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

const props = defineProps<AppearanceProps>();
const { choices, selected, panelTheme, locked, pending, choose } =
    useThemeChoice(props);
</script>

<template>
    <Head title="Appearance settings" />

    <h1 class="sr-only">{{ $t('Appearance settings') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Appearance settings"
            description="Update the appearance settings for your account"
        />
        <AppearanceTabs />
    </div>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Language"
            description="Choose the language of the panel"
        />
        <LanguageSwitcher />
    </div>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Theme"
            description="Choose the theme you see. Others keep theirs, and the sign-in page keeps the panel's theme."
        />
        <p v-if="locked" class="text-sm text-muted-foreground">
            {{ $t('The panel is limited to the Default theme for recovery.') }}
        </p>
        <div
            v-else
            role="radiogroup"
            :aria-label="$t('Theme')"
            class="grid gap-2 sm:grid-cols-2"
        >
            <button
                type="button"
                role="radio"
                :aria-checked="selected === null"
                :disabled="pending"
                class="rounded-md border p-3 text-left text-sm transition-colors hover:bg-accent disabled:opacity-60 aria-checked:border-primary aria-checked:ring-1 aria-checked:ring-primary"
                @click="choose(null)"
            >
                <span class="block font-medium">{{
                    $t('Same as the panel')
                }}</span>
                <span class="block text-muted-foreground">{{
                    $t('Now :theme', { theme: panelTheme })
                }}</span>
            </button>
            <button
                v-for="item in choices"
                :key="item.key"
                type="button"
                role="radio"
                :aria-checked="selected === item.key"
                :disabled="pending"
                class="rounded-md border p-3 text-left text-sm transition-colors hover:bg-accent disabled:opacity-60 aria-checked:border-primary aria-checked:ring-1 aria-checked:ring-primary"
                @click="choose(item.key)"
            >
                <span class="block font-medium">{{ item.name }}</span>
                <span v-if="item.version" class="block text-muted-foreground">{{
                    item.version
                }}</span>
            </button>
        </div>
    </div>
</template>
