<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { screenLinks, type ThemesProps } from '@proxmotion/theme-sdk';
import ThemeManager from '../../../components/ThemeManager.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Manage panel themes', href: screenLinks.themes() },
        ],
    },
});

defineProps<{ manage: ThemesProps }>();
</script>

<template>
    <section class="compass-panel space-y-6" data-compass="admin/themes/Index">
        <Head :title="$t('Manage panel themes')" />
        <h1 class="text-xl font-semibold">{{ $t('Manage panel themes') }}</h1>
        <p class="text-sm text-muted-foreground">
            {{
                $t(
                    'The panel theme applies to the sign-in page and to users who follow the panel setting.',
                )
            }}
        </p>
        <ThemeManager v-bind="manage" />
    </section>
</template>
