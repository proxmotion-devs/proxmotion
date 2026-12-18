<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useLayoutLinks } from '@proxmotion/theme-sdk';
const { settings: sidebarNavItems } = useLayoutLinks();
</script>

<template>
    <div class="px-4 py-6">
        <Heading
            class="mb-6"
            title="Settings"
            description="Manage your profile and account settings"
        />

        <div class="flex flex-col lg:flex-row lg:space-x-12">
            <aside class="w-full max-w-xl lg:w-48">
                <nav
                    class="flex flex-col space-y-1 space-x-0"
                    :aria-label="$t('Settings')"
                >
                    <Button
                        v-for="item in sidebarNavItems"
                        :key="item.href.url"
                        variant="ghost"
                        :class="[
                            'w-full justify-start',
                            { 'bg-muted': item.active },
                        ]"
                        as-child
                    >
                        <Link
                            :href="item.href"
                            :aria-current="item.active ? 'page' : undefined"
                        >
                            {{ $t(item.title) }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="flex-1 md:max-w-2xl">
                <section class="max-w-xl space-y-12">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
