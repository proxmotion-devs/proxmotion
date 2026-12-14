<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes/admin';
import type { Props } from '@/screens/errors/Show';
import { useShow } from '@/screens/errors/Show';

/**
 * The panel's page for a request that failed: forbidden, not found, server
 * error or maintenance (`App\Http\ErrorPages`). Administrators get a way back
 * to the dashboard; anyone else (a customer on the console page) only Try
 * again.
 */
const props = defineProps<Props>();
const { text, signedIn } = useShow(props);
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
        <div class="flex flex-wrap justify-center gap-2">
            <Button
                v-if="status === 500 || status === 503"
                variant="outline"
                data-test="error-retry"
                @click="router.reload()"
            >
                {{ $t('Try again') }}
            </Button>
            <Button v-if="signedIn" as-child data-test="error-dashboard">
                <Link :href="dashboard()">{{
                    $t('Back to the dashboard')
                }}</Link>
            </Button>
        </div>
    </div>
</template>
