<script setup lang="ts">
import { useLayoutLinks, type AuthLayoutProps } from '@proxmotion/theme-sdk';
import { Link } from '@inertiajs/vue3';
import AppLogo from '@/components/AppLogo.vue';
import LanguageSwitcher from '@/components/LanguageSwitcher.vue';

const { home } = useLayoutLinks();
defineProps<AuthLayoutProps>();
</script>
<template>
    <div class="harbor-auth">
        <div class="harbor-coast" aria-hidden="true"></div>
        <div class="relative flex flex-col bg-card">
            <div class="flex items-center justify-between gap-2 p-4 sm:p-8">
                <Link
                    :href="home"
                    class="harbor-brand flex min-w-0 items-center gap-2"
                    ><AppLogo
                /></Link>
                <LanguageSwitcher />
            </div>
            <div
                class="mx-auto my-auto w-full max-w-md px-6 py-5 sm:px-10 sm:py-10"
            >
                <header class="mb-8 space-y-2">
                    <h1 class="text-3xl font-bold tracking-tight">
                        {{ $t(title ?? '') }}
                    </h1>
                    <p v-if="description" class="text-sm text-muted-foreground">
                        {{ $t(description) }}
                    </p>
                </header>
                <slot />
            </div>
        </div>
    </div>
</template>
