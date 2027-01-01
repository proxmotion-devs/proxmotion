<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    type DnsProvidersProps,
    useDnsProviders,
    networkRemoval,
    useLocale,
    networkLinks,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'DNS providers', href: networkLinks.dnsProviders() },
        ],
    },
});
defineProps<DnsProvidersProps>();

const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm(translate('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: translate } = useLocale();
const remove = networkRemoval;
const {
    driverOptions,
    dialogOpen,
    editing,
    form,
    openForm,
    submit,
    pending,
    busy,
    runTest,
} = useDnsProviders();
</script>
<template>
    <Head :title="$t('DNS providers')" />
    <section
        class="compass-panel grid gap-4"
        data-compass="dns-providers/Index"
    >
        <h1>{{ $t('DNS providers') }}</h1>
        <button @click="openForm(null)">{{ $t('Add DNS provider') }}</button>
        <article v-for="p in providers" :key="p.uuid">
            <h2>{{ p.name }}</h2>
            <p>
                {{
                    p.driver === 'powerdns'
                        ? 'PowerDNS'
                        : p.driver === 'cloudflare'
                          ? 'Cloudflare'
                          : $t('Record only (export by hand)')
                }}
                · {{ p.api_url }} ·
                {{ $t(':count IP pools', { count: String(p.ip_pools_count) }) }}
            </p>
            <button
                v-if="p.driver !== 'none'"
                :disabled="pending !== null"
                :aria-busy="busy(p.uuid)"
                @click="runTest(p)"
            >
                {{ $t('Test connection') }}
            </button>
            <button @click="openForm(p)">{{ $t('Edit') }}</button>
            <button
                :disabled="removing"
                @click="
                    confirmRemoval(p.name, (done) =>
                        remove.provider(p.uuid, done),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form v-if="dialogOpen" class="grid gap-3" @submit.prevent="submit">
            <label
                >{{ $t('Name')
                }}<input v-model="form.name" type="text" required /></label
            ><label
                >{{ $t('Driver')
                }}<select v-model="form.driver">
                    <option
                        v-for="o in driverOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <template v-if="form.driver === 'powerdns'"
                ><label
                    >{{ $t('API URL')
                    }}<input
                        v-model="form.api_url"
                        type="url"
                        required /></label
                ><label
                    >{{ $t('Server ID')
                    }}<input v-model="form.server_id" type="text" /></label
                ><label
                    >{{ $t('API key')
                    }}<input
                        v-model="form.api_key"
                        type="password"
                        autocomplete="new-password"
                /></label>
                <p v-if="editing?.has_api_key">
                    {{ $t('Leave empty to keep the current key.') }}
                </p></template
            >
            <template v-if="form.driver === 'cloudflare'">
                <p>
                    {{
                        $t(
                            'The reverse zone must already exist in Cloudflare. Use a scoped token with Zone DNS Edit and Zone Read.',
                        )
                    }}
                </p>
                <label
                    >{{ $t('API token')
                    }}<input
                        v-model="form.api_token"
                        type="password"
                        autocomplete="new-password"
                /></label>
                <p v-if="editing?.has_api_token">
                    {{ $t('Leave empty to keep the current key.') }}
                </p>
                <label
                    >{{ $t('TTL (seconds)')
                    }}<input
                        v-model.number="form.default_ttl"
                        type="number"
                        min="1"
                        max="86400"
                /></label>
            </template>
            <p v-for="(msg, key) in form.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="form.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="form.processing"
                @click="dialogOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
    </section>
</template>
