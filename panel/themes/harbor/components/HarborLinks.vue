<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import type { NavGroup } from '@proxmotion/theme-sdk';
import { useCurrentUrl } from '@proxmotion/theme-sdk';
defineProps<{ group: NavGroup }>();
const { isCurrentUrl } = useCurrentUrl();
</script>
<template>
    <template
        v-for="item in group.items"
        :key="typeof item.href === 'string' ? item.href : item.href.url"
    >
        <DropdownMenuItem as-child>
            <Link
                :href="item.href"
                :aria-current="isCurrentUrl(item.href) ? 'page' : undefined"
                ><component :is="item.icon" />{{
                    item.literal ? item.title : $t(item.title)
                }}<span v-if="item.badge" class="harbor-new">{{
                    $t(item.badge)
                }}</span></Link
            >
        </DropdownMenuItem>
        <DropdownMenuItem
            v-for="sub in item.items"
            :key="typeof sub.href === 'string' ? sub.href : sub.href.url"
            as-child
            ><Link class="pl-8" :href="sub.href">{{
                sub.literal ? sub.title : $t(sub.title)
            }}</Link></DropdownMenuItem
        >
    </template>
</template>
