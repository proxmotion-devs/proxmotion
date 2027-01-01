<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    useMaintenanceBanner,
    useLayoutLinks,
    useNavigation,
    useAuth,
    useBranding,
    type AppLayoutProps,
} from '@proxmotion/theme-sdk';
import UserMenuContent from '../components/UserMenuContent.vue';
import UnsavedChangesGuard from '../components/UnsavedChangesGuard.vue';
import ServerQuickFind from '../components/admin/ServerQuickFind.vue';
import AlertBell from '../components/admin/alerts/AlertBell.vue';
defineProps<AppLayoutProps>();
const { user } = useAuth();
const { active, canManage, duration, end, pending } = useMaintenanceBanner();
const branding = useBranding();
const groups = useNavigation();
const { dashboard, isActive } = useLayoutLinks();
</script>
<template>
    <a href="#main-content" class="skip">{{ $t('Skip to content') }}</a>
    <header v-if="user" class="bar">
        <Link :href="dashboard">{{ branding.name }}</Link>
        <ServerQuickFind /><AlertBell />
        <UserMenuContent :user="user" />
    </header>
    <nav v-if="user" class="bar">
        <details v-for="group in groups" :key="group.title">
            <summary>{{ $t(group.title) }}</summary>
            <ul>
                <li v-for="item in group.items" :key="item.href.url">
                    <Link
                        :href="item.href"
                        :aria-current="isActive(item.href) ? 'page' : undefined"
                        >{{ item.literal ? item.title : $t(item.title) }}
                        <small v-if="item.badge">{{
                            $t(item.badge)
                        }}</small></Link
                    >
                    <ul v-if="item.items">
                        <li v-for="child in item.items" :key="child.href.url">
                            <Link
                                :href="child.href"
                                :aria-current="
                                    isActive(child.href) ? 'page' : undefined
                                "
                                >{{
                                    child.literal
                                        ? child.title
                                        : $t(child.title)
                                }}</Link
                            >
                        </li>
                    </ul>
                </li>
            </ul>
        </details>
    </nav>
    <main id="main-content" tabindex="-1">
        <ol v-if="breadcrumbs?.length" class="bar">
            <li v-for="(crumb, index) in breadcrumbs" :key="index">
                <Link :href="crumb.href">{{
                    crumb.literal ? crumb.title : $t(crumb.title)
                }}</Link>
            </li>
        </ol>
        <aside
            v-if="active"
            role="status"
            class="bar rounded-lg border border-status-warning-border bg-status-warning"
        >
            <strong>⚠ {{ $t('Customer maintenance is active') }}</strong>
            <span>{{ duration }}</span>
            <button
                v-if="canManage"
                type="button"
                :disabled="!!pending"
                @click="end"
            >
                {{
                    pending ? $t('Ending maintenance…') : $t('End maintenance')
                }}
            </button>
        </aside>
        <slot />
    </main>
    <UnsavedChangesGuard />
</template>
<style scoped>
.skip {
    position: absolute;
    inset-inline-start: 1rem;
    transform: translateY(-150%);
    z-index: 40;
    background: var(--background);
}
.skip:focus {
    transform: none;
}
.bar {
    display: flex;
    flex-wrap: wrap;
    gap: 0.8rem;
    align-items: flex-start;
    padding: 1rem;
    border-bottom: 1px solid currentColor;
}
.bar > * {
    min-width: 0;
    max-width: 100%;
    overflow-wrap: anywhere;
}
summary {
    cursor: pointer;
}
ul {
    padding-inline-start: 1rem;
}
[aria-current] {
    font-weight: bold;
    text-decoration: underline;
}
main {
    padding: clamp(0.5rem, 3vw, 2rem);
    min-width: 0;
}
</style>
