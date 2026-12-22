<script setup lang="ts">
import MaintenanceBanner from '@/components/admin/MaintenanceBanner.vue';
import {
    useNavigation,
    useAuth,
    useLayoutLinks,
    type AppLayoutProps,
} from '@proxmotion/theme-sdk';
import { Link } from '@inertiajs/vue3';

import { ChevronDown, Menu } from '@lucide/vue';
import HarborLinks from '../components/HarborLinks.vue';
import AlertBell from '@/components/admin/alerts/AlertBell.vue';
import ServerQuickFind from '@/components/admin/ServerQuickFind.vue';
import AppLogo from '@/components/AppLogo.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import SkipLink from '@/components/SkipLink.vue';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuLabel,
} from '@/components/ui/dropdown-menu';
import { Toaster } from '@/components/ui/sonner';
import UnsavedChangesGuard from '@/components/UnsavedChangesGuard.vue';
import UserInfo from '@/components/UserInfo.vue';
import UserMenuContent from '@/components/UserMenuContent.vue';

import { useMainNavigationGroups } from '@proxmotion/theme-sdk';

defineProps<AppLayoutProps>();
const { user } = useAuth();
const groups = useMainNavigationGroups(useNavigation());
const { dashboard, isActive } = useLayoutLinks();
</script>
<template>
    <SkipLink />
    <header class="harbor-mast">
        <div class="harbor-width flex h-16 items-center gap-3">
            <DropdownMenu>
                <DropdownMenuTrigger
                    class="harbor-mobile rounded-lg p-2 lg:hidden"
                    :aria-label="$t('Toggle sidebar')"
                    ><Menu class="size-5"
                /></DropdownMenuTrigger>
                <DropdownMenuContent align="start" class="w-72">
                    <template v-for="group in groups" :key="group.title">
                        <DropdownMenuLabel class="text-muted-foreground">{{
                            $t(group.title)
                        }}</DropdownMenuLabel>
                        <HarborLinks :group="group" />
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
            <Link
                :href="dashboard"
                class="harbor-brand flex min-w-0 items-center gap-2"
                ><AppLogo
            /></Link>
            <div class="ml-auto flex shrink-0 items-center gap-2 sm:gap-4">
                <ServerQuickFind /><AlertBell />
                <DropdownMenu v-if="user">
                    <DropdownMenuTrigger
                        class="harbor-profile flex items-center gap-2 rounded-lg"
                        :aria-label="user.name"
                        ><UserInfo :user="user" /><ChevronDown
                            class="hidden size-4 md:block"
                    /></DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-56"
                        ><UserMenuContent :user="user"
                    /></DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>
        <nav class="harbor-nav hidden lg:block">
            <div class="harbor-width flex items-stretch">
                <DropdownMenu v-for="group in groups" :key="group.title">
                    <DropdownMenuTrigger
                        class="harbor-tab"
                        :class="{
                            'harbor-active': group.items.some(
                                (item) =>
                                    isActive(item.href) ||
                                    (item.title !== 'Dashboard' &&
                                        isActive(item.href, true)) ||
                                    item.items?.some((child) =>
                                        isActive(child.href, true),
                                    ),
                            ),
                        }"
                    >
                        {{ $t(group.title)
                        }}<span
                            v-if="group.items.some((item) => item.badge)"
                            class="size-1.5 rounded-full bg-amber-300"
                        ></span
                        ><ChevronDown class="size-3.5" />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" class="min-w-60">
                        <HarborLinks :group="group" />
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </nav>
    </header>
    <main
        id="main-content"
        tabindex="-1"
        class="harbor-width harbor-main relative min-w-0 overflow-x-clip outline-none"
    >
        <div v-if="breadcrumbs?.length" class="mb-4">
            <Breadcrumbs :breadcrumbs="breadcrumbs" />
        </div>
        <MaintenanceBanner />
        <slot />
    </main>
    <Toaster /><UnsavedChangesGuard />
</template>
