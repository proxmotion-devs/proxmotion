<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useErrorPage, type ErrorPageProps } from '@proxmotion/theme-sdk';
const props = defineProps<ErrorPageProps>();
const { text, retry, canRetry, recovery } = useErrorPage(props);
</script>
<template>
    <section class="compass-panel space-y-4" data-compass="errors/Show">
        <Head :title="$t(text.title)" />
        <p>{{ $t('Error :status', { status: String(status) }) }}</p>
        <button v-if="canRetry" @click="retry">{{ $t('Try again') }}</button>
        <Link v-if="recovery" :href="recovery">{{
            $t('Back to the dashboard')
        }}</Link>
    </section>
</template>
