<script setup lang="ts">
import AlertBell from '@/components/admin/alerts/AlertBell.vue';
import ServerQuickFind from '@/components/admin/ServerQuickFind.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import type { BreadcrumbItem } from '@proxmotion/theme-sdk';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);
</script>

<template>
    <header
        class="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-6 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex min-w-0 items-center gap-2">
            <!-- 36px: the only way into the menu on a phone; named in the page language. -->
            <SidebarTrigger
                class="-ml-1 h-9 w-9"
                :aria-label="$t('Toggle sidebar')"
            />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </template>
        </div>
        <div class="ml-auto flex shrink-0 items-center gap-1">
            <AlertBell />
            <ServerQuickFind />
        </div>
    </header>
</template>
