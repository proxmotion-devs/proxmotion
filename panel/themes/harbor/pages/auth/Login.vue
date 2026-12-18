<script setup lang="ts">
import Content from '@default/pages/auth/Login.vue';
import type { LoginProps as Props } from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        title: 'Log in to your account',
        description: 'Enter your email and password below to log in',
    },
});
defineProps<Props>();
</script>

<template>
    <section class="harbor-login">
        <Content v-bind="$props" />
    </section>
</template>
