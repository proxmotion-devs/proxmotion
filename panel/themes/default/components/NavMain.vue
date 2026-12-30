<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@proxmotion/theme-sdk';
import type { NavGroup } from '@proxmotion/theme-sdk';

type Item = NavGroup['items'][number];

defineProps<{
    groups: NavGroup[];
}>();

const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

// Sub-pages may have addresses of their own, not under their parent's.
const isOpen = (item: Item) =>
    isCurrentOrParentUrl(item.href) ||
    (item.items ?? []).some((child) => isCurrentOrParentUrl(child.href));

// A collapsed (icon only) sidebar has no room for sub-pages: the item then
// links to its own page, which opens the first of them.
const { state, isMobile } = useSidebar();

// The panel's own focus ring (neutral, 3px at 50%: DESIGN.md), not the
// generated sidebar's 2px one; sub-pages get 32px targets instead of 28px.
const focusRing = 'focus-visible:ring-[3px] ring-ring/50';
const subItem = `h-8 ${focusRing}`;
</script>

<template>
    <SidebarGroup
        v-for="group in groups"
        :key="group.title"
        class="px-2 py-0"
        :data-test="`nav-section-${group.title}`"
    >
        <SidebarGroupLabel>{{ $t(group.title) }}</SidebarGroupLabel>
        <SidebarMenu>
            <template
                v-for="item in group.items"
                :key="
                    typeof item.href === 'string' ? item.href : item.href.url
                "
            >
                <Collapsible
                    v-if="
                        item.items?.length && (state === 'expanded' || isMobile)
                    "
                    as-child
                    :default-open="isOpen(item)"
                    class="group/collapsible"
                >
                    <SidebarMenuItem :data-test="`nav-group-${item.title}`">
                        <CollapsibleTrigger as-child>
                            <SidebarMenuButton
                                :class="focusRing"
                                :is-active="isOpen(item)"
                                :tooltip="
                                    item.literal ? item.title : $t(item.title)
                                "
                            >
                                <component :is="item.icon" />
                                <span>{{
                                    item.literal ? item.title : $t(item.title)
                                }}</span>
                                <ChevronRight
                                    class="ml-auto transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90"
                                />
                            </SidebarMenuButton>
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <SidebarMenuSub>
                                <SidebarMenuSubItem
                                    v-for="child in item.items"
                                    :key="
                                        typeof child.href === 'string'
                                            ? child.href
                                            : child.href.url
                                    "
                                >
                                    <SidebarMenuSubButton
                                        :class="subItem"
                                        as-child
                                        :is-active="isCurrentUrl(child.href)"
                                    >
                                        <Link :href="child.href">
                                            <span>{{
                                                child.literal
                                                    ? child.title
                                                    : $t(child.title)
                                            }}</span>
                                        </Link>
                                    </SidebarMenuSubButton>
                                </SidebarMenuSubItem>
                            </SidebarMenuSub>
                        </CollapsibleContent>
                    </SidebarMenuItem>
                </Collapsible>
                <SidebarMenuItem v-else>
                    <SidebarMenuButton
                        :class="focusRing"
                        as-child
                        :is-active="
                            item.items?.length
                                ? isOpen(item)
                                : isCurrentUrl(item.href)
                        "
                        :tooltip="item.literal ? item.title : $t(item.title)"
                    >
                        <Link :href="item.href">
                            <component :is="item.icon" />
                            <span>{{
                                item.literal ? item.title : $t(item.title)
                            }}</span>
                            <span
                                v-if="item.badge"
                                class="ml-auto rounded-full bg-primary px-2 py-0.5 text-xs text-primary-foreground group-data-[collapsible=icon]:hidden"
                                >{{ $t(item.badge) }}</span
                            >
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </template>
        </SidebarMenu>
    </SidebarGroup>
</template>
