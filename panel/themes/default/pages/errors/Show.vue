<script setup lang="ts">
import { type ErrorPageProps, useErrorPage } from '@proxmotion/theme-sdk';
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';

/**
 * The panel's page for a request that failed: forbidden, not found, server
 * error or maintenance (`App\Http\ErrorPages`). Administrators get a way back
 * to the dashboard; anyone else (a customer on the console page) only Try
 * again.
 */
const props = defineProps<ErrorPageProps>();
const { text, recovery, retry, canRetry } = useErrorPage(props);
</script>

<template>
    <Head :title="text.title" />

    <div class="flex flex-col items-center gap-4">
        <p
            class="font-mono text-sm text-muted-foreground tabular-nums"
            data-test="error-status"
        >
            {{ $t('Error :status', { status: String(status) }) }}
        </p>
        <p
            v-if="reference"
            class="text-xs text-muted-foreground"
            data-test="error-reference"
        >
            {{ $t('Reference: :reference', { reference }) }}
        </p>
        <div class="flex flex-wrap justify-center gap-2">
            <Button
                v-if="canRetry"
                variant="outline"
                data-test="error-retry"
                @click="retry()"
            >
                {{ $t('Try again') }}
            </Button>
            <Button v-if="recovery" as-child data-test="error-dashboard">
                <Link :href="recovery">{{ $t('Back to the dashboard') }}</Link>
            </Button>
        </div>
    </div>
</template>
