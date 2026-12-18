<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useAccountMenu, type StaffIdentity } from '@proxmotion/theme-sdk';
defineProps<{ user: StaffIdentity }>();
const { profile, logout, beforeLogout } = useAccountMenu();
</script>
<template>
    <details>
        <summary>{{ user.name }}</summary>
        <p>{{ user.email }}</p>
        <Link :href="profile">{{ $t('Settings') }}</Link>
        <Link as="button" :href="logout" @click="beforeLogout">{{
            $t('Log out')
        }}</Link>
    </details>
</template>
