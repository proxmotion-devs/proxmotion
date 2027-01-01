<script setup lang="ts">
import {
    useDnsProviders,
    type DnsProvidersProps,
    networkRemoval,
    networkLinks,
} from '@proxmotion/theme-sdk';
import { Head } from '@inertiajs/vue3';
import { Pencil, Plug, Plus } from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Input } from '@/components/ui/input';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'DNS providers', href: networkLinks.dnsProviders() },
        ],
    },
});

defineProps<DnsProvidersProps>();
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
const removeItem = networkRemoval.provider;
</script>

<template>
    <Head title="DNS providers" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="DNS providers"
                description="Where reverse DNS (PTR records) of IP pools is published. Pools without a provider keep PTRs for export."
            />
            <Button @click="openForm(null)">
                <Plus class="h-4 w-4" />
                {{ $t('Add DNS provider') }}
            </Button>
        </div>

        <ul
            v-if="providers.length > 0"
            class="flex flex-col divide-y rounded-xl border"
        >
            <li
                v-for="provider in providers"
                :key="provider.uuid"
                class="flex flex-wrap items-center justify-between gap-4 p-4"
            >
                <div class="min-w-0 text-sm">
                    <p class="font-medium">{{ provider.name }}</p>
                    <p class="text-muted-foreground">
                        {{
                            provider.driver === 'powerdns'
                                ? `PowerDNS · ${provider.api_url} · ${provider.server_id}`
                                : provider.driver === 'cloudflare'
                                  ? 'Cloudflare'
                                  : $t('Record only (export by hand)')
                        }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{
                            $t(':count IP pools', {
                                count: String(provider.ip_pools_count),
                            })
                        }}
                    </p>
                </div>
                <div class="flex gap-1">
                    <Button
                        v-if="provider.driver !== 'none'"
                        variant="outline"
                        size="sm"
                        :disabled="pending !== null"
                        @click="runTest(provider)"
                    >
                        <Spinner v-if="busy(provider.uuid)" />
                        <Plug v-else class="h-4 w-4" />
                        {{ $t('Test connection') }}
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="$t('Edit')"
                        @click="openForm(provider)"
                    >
                        <Pencil class="h-4 w-4" />
                    </Button>
                    <DeletePrompt
                        :submit="(finish) => removeItem(provider.uuid, finish)"
                        :name="provider.name"
                    />
                </div>
            </li>
        </ul>
        <p
            v-else
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                $t(
                    'No DNS providers yet. Reverse DNS is recorded in the panel until you add one.',
                )
            }}
        </p>
    </div>

    <FormDialog
        v-model:open="dialogOpen"
        :title="editing ? 'Edit DNS provider' : 'Add DNS provider'"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField label="Name" for="name" :error="form.errors.name">
            <Input id="name" v-model="form.name" required maxlength="100" />
        </FormField>
        <FormField label="Driver" for="driver" :error="form.errors.driver">
            <NativeSelect
                id="driver"
                v-model="form.driver"
                :options="driverOptions"
            />
        </FormField>
        <template v-if="form.driver === 'powerdns'">
            <FormField
                label="API URL"
                for="api_url"
                :error="form.errors.api_url"
                hint="Base URL of the PowerDNS web server, e.g. https://ns1.example.com:8081"
            >
                <Input
                    id="api_url"
                    v-model="form.api_url"
                    type="url"
                    class="font-mono"
                    placeholder="https://ns1.example.com:8081"
                />
            </FormField>
            <FormField
                label="Server ID"
                for="server_id"
                :error="form.errors.server_id"
            >
                <Input
                    id="server_id"
                    v-model="form.server_id"
                    class="font-mono"
                />
            </FormField>
            <FormField
                label="API key"
                for="api_key"
                :error="form.errors.api_key"
                :hint="
                    editing?.has_api_key
                        ? 'Leave empty to keep the current key.'
                        : undefined
                "
            >
                <Input
                    id="api_key"
                    v-model="form.api_key"
                    type="password"
                    autocomplete="new-password"
                />
            </FormField>
        </template>
        <template v-if="form.driver === 'cloudflare'">
            <p class="text-sm text-muted-foreground">
                {{
                    $t(
                        'The reverse zone must already exist in Cloudflare. Use a scoped token with Zone DNS Edit and Zone Read.',
                    )
                }}
            </p>
            <FormField
                label="API token"
                for="api_token"
                :error="form.errors.api_token"
                :hint="
                    editing?.has_api_token
                        ? 'Leave empty to keep the current key.'
                        : undefined
                "
                ><Input
                    id="api_token"
                    v-model="form.api_token"
                    type="password"
                    autocomplete="new-password"
            /></FormField>
            <FormField
                label="TTL (seconds)"
                for="default_ttl"
                :error="form.errors.default_ttl"
                ><Input
                    id="default_ttl"
                    v-model.number="form.default_ttl"
                    type="number"
                    min="1"
                    max="86400"
            /></FormField>
        </template>
    </FormDialog>
</template>
