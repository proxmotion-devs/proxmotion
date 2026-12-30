<script setup lang="ts">
import { useFormatters, type ExtensionDetails } from '@proxmotion/theme-sdk';

defineProps<{ details: ExtensionDetails }>();
const { formatBytes } = useFormatters();
</script>

<template>
    <dl
        class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[max-content_minmax(0,1fr)] [&_dd]:wrap-anywhere [&_dt]:text-muted-foreground"
    >
        <template v-if="details.notes">
            <dt>{{ $t('What is new') }}</dt>
            <dd class="whitespace-pre-line">{{ details.notes }}</dd>
        </template>
        <template v-if="details.requests.length">
            <dt>{{ $t('What it may send to a device') }}</dt>
            <dd>
                <ul class="grid gap-1">
                    <li v-for="request in details.requests" :key="request">
                        <code class="text-xs">{{ request }}</code>
                    </li>
                </ul>
            </dd>
        </template>
        <template v-if="details.permissions?.length">
            <dt>{{ $t('What it may read from the panel') }}</dt>
            <dd>
                <ul class="grid gap-1">
                    <li v-for="item in details.permissions" :key="item">
                        {{ $t(item) }}
                    </li>
                </ul>
                <p class="mt-1 text-muted-foreground">
                    {{
                        $t(
                            'Always only what the administrator who opens it may see.',
                        )
                    }}
                </p>
            </dd>
        </template>
        <dt>{{ $t('Key of the publisher (SHA-256)') }}</dt>
        <dd>
            <code v-if="details.fingerprint" class="text-xs">{{
                details.fingerprint
            }}</code>
            <template v-else>{{
                $t('None. The signed catalog vouches for this package.')
            }}</template>
        </dd>
        <template v-if="details.panel">
            <dt>{{ $t('Panel versions') }}</dt>
            <dd>{{ details.panel }}</dd>
        </template>
        <template v-if="Object.keys(details.dependencies).length">
            <dt>{{ $t('Needs') }}</dt>
            <dd>
                {{
                    Object.entries(details.dependencies)
                        .map(([id, range]) => `${id} ${range}`)
                        .join(', ')
                }}
            </dd>
        </template>
        <dt>{{ $t('Languages') }}</dt>
        <dd>{{ details.languages.join(', ') }}</dd>
        <dt>{{ $t('Size') }}</dt>
        <dd>{{ formatBytes(details.size) }}</dd>
        <template v-if="details.homepage">
            <dt>{{ $t('Website') }}</dt>
            <dd>
                <a
                    :href="details.homepage"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="underline"
                    >{{ details.homepage }}</a
                >
            </dd>
        </template>
    </dl>
</template>
