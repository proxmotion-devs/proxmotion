<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import type { NavGroup } from '@/composables/useMainNavigation';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
defineProps<{ group: NavGroup }>();
const { isCurrentUrl } = useCurrentUrl();
</script>
<template>
    <template v-for="item in group.items" :key="item.title">
        <DropdownMenuItem as-child>
            <Link
                :href="item.href"
                :aria-current="isCurrentUrl(item.href) ? 'page' : undefined"
                ><component :is="item.icon" />{{ $t(item.title)
                }}<span v-if="item.badge" class="harbor-new">{{
                    $t(item.badge)
                }}</span></Link
            >
        </DropdownMenuItem>
        <DropdownMenuItem v-for="sub in item.items" :key="sub.title" as-child
            ><Link class="pl-8" :href="sub.href">{{
                $t(sub.title)
            }}</Link></DropdownMenuItem
        >
    </template>
</template>
