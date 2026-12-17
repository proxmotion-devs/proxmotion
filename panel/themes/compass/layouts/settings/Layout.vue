<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useLayoutLinks } from '@proxmotion/theme-sdk';
const { settings } = useLayoutLinks();
</script>

<template>
    <section class="compass-panel space-y-6" data-compass="settings">
        <header class="space-y-2">
            <h1>{{ $t('Settings') }}</h1>
            <p class="text-muted-foreground">
                {{ $t('Manage your profile and account settings') }}
            </p>
        </header>
        <nav
            :aria-label="$t('Settings')"
            class="flex flex-wrap gap-2 border-b pb-4"
        >
            <Link
                v-for="item in settings"
                :key="item.href.url"
                :href="item.href"
                :aria-current="item.active ? 'page' : undefined"
                class="rounded-full border px-4 py-2 text-sm focus-visible:outline-2 aria-[current=page]:bg-primary aria-[current=page]:text-primary-foreground"
            >
                {{ $t(item.title) }}
            </Link>
        </nav>
        <slot />
    </section>
</template>
