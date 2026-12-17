<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import {
    useAppPackage,
    type AppPackageProps,
    screenLinks,
} from '@proxmotion/theme-sdk';
const props = defineProps<AppPackageProps>();
const ui = reactive(useAppPackage(props));
</script>
<template>
    <Head :title="$t('Install package')" />
    <section class="grid gap-4">
        <h1>{{ $t('Install package') }}</h1>
        <h2>{{ props.package.name }} · {{ props.package.version }}</h2>
        <p>
            {{ props.package.slug }} · {{ props.package.platform }} ·
            {{ props.package.category }}
        </p>
        <p>{{ ui.description }}</p>
        <strong>{{ $t(ui.statuses[status].label) }} {{ current }}</strong>
        <p>{{ $t(ui.explanations[status]) }}</p>
        <ul>
            <li v-for="file in props.package.files" :key="file">{{ file }}</li>
        </ul>
        <pre class="overflow-auto">{{ diff }}</pre>
        <button
            type="button"
            @click="ui.install"
            v-if="ui.statuses[status].installable"
            :disabled="ui.installing"
        >
            {{ $t('Install package') }}
        </button>
        <Link :href="screenLinks.apps()">{{ $t('Cancel') }}</Link>
    </section>
</template>
