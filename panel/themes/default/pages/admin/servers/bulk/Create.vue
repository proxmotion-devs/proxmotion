<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import FormDialog from '@/components/admin/FormDialog.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as locationSettings } from '@/routes/admin/locations';
import { show } from '@/routes/admin/server-batches';
import { index } from '@/routes/admin/servers';
import type { Props } from '@/screens/admin/servers/bulk/Create';
import { useCreate } from '@/screens/admin/servers/bulk/Create';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: 'Bulk create servers' },
        ],
    },
});

const props = defineProps<Props>();
const {
    resourceFields,
    form,
    locationOptions,
    custom,
    resources,
    summary,
    templates,
    networks,
    reviewOpen,
    capacity,
    checking,
    previewFailed,
    partial,
    canReview,
    review,
    submit,
} = useCreate(props);
</script>

<template>
    <Head :title="$t('Bulk create servers')" />
    <div class="flex max-w-3xl flex-col gap-6 p-4">
        <Heading
            title="Bulk create servers"
            description="Create servers with the same resources and OS template. Addresses and hostnames are assigned automatically."
        />

        <p
            v-if="
                !locations.length || locations.some(({ disabled }) => disabled)
            "
            class="text-sm text-muted-foreground"
        >
            {{
                $t(
                    'Bulk creation requires a location with a hostname template.',
                )
            }}
            <Link :href="locationSettings()" class="underline">{{
                $t('Location settings')
            }}</Link>
        </p>

        <form class="grid gap-4" @submit.prevent="review">
            <div class="grid gap-2">
                <Label for="bulk-location">{{ $t('Location') }}</Label>
                <NativeSelect
                    id="bulk-location"
                    v-model="form.location"
                    :options="locationOptions"
                    placeholder="Select a location"
                    required
                />
                <InputError :message="form.errors.location" />
            </div>
            <div class="grid gap-2">
                <Label for="bulk-resource-mode">{{ $t('Resources') }}</Label>
                <select
                    id="bulk-resource-mode"
                    v-model="form.resource_mode"
                    class="h-9 rounded-md border border-input bg-background px-3 text-sm"
                >
                    <option value="package">{{ $t('Package') }}</option>
                    <option value="custom">{{ $t('Custom resources') }}</option>
                </select>
                <InputError :message="form.errors.resource_mode" />
            </div>
            <div v-if="!custom" class="grid gap-2">
                <Label for="bulk-package">{{ $t('Package') }}</Label>
                <NativeSelect
                    id="bulk-package"
                    v-model="form.package"
                    :options="packages"
                    placeholder="Select a package"
                    required
                />
                <InputError :message="form.errors.package" />
            </div>
            <div v-else class="grid gap-4 sm:grid-cols-2">
                <div
                    v-for="field in resourceFields"
                    :key="field.key"
                    class="grid gap-2"
                >
                    <Label :for="'bulk-' + field.key">{{
                        $t(field.label)
                    }}</Label>
                    <Input
                        :id="'bulk-' + field.key"
                        v-model.number="form[field.key]"
                        type="number"
                        :min="field.min"
                        :max="field.max"
                        required
                    />
                    <InputError :message="form.errors[field.key]" />
                </div>
            </div>
            <div class="grid gap-2">
                <Label for="bulk-template">{{ $t('OS template') }}</Label>
                <NativeSelect
                    id="bulk-template"
                    v-model="form.os_template"
                    :options="templates"
                    placeholder="Select an OS template"
                    required
                />
                <InputError :message="form.errors.os_template" />
            </div>
            <div class="grid gap-2">
                <Label for="bulk-network">{{ $t('Network model') }}</Label>
                <NativeSelect
                    id="bulk-network"
                    v-model="form.network_model"
                    :options="networks"
                    placeholder="Select a network model"
                    required
                />
                <InputError :message="form.errors.network_model" />
            </div>
            <div class="grid gap-2">
                <Label for="bulk-quantity">{{ $t('Number of servers') }}</Label>
                <input
                    id="bulk-quantity"
                    v-model.number="form.quantity"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                    type="number"
                    min="2"
                    :max="maxQuantity"
                    required
                />
                <InputError :message="form.errors.quantity" />
            </div>
            <InputError :message="form.errors.request_uuid" />
            <div class="flex flex-wrap gap-2">
                <Button type="submit" :disabled="!canReview">
                    {{ $t('Review installation') }}
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="index()">{{ $t('Cancel') }}</Link>
                </Button>
            </div>
        </form>

        <FormDialog
            v-model:open="reviewOpen"
            title="Requested resources"
            description="Capacity and addresses are checked when each server is reserved."
            :submit-label="
                partial ? 'Allow partial installation' : 'Queue installation'
            "
            :processing="checking"
            :submit-disabled="!canReview || !capacity"
            @submit="submit"
        >
            <dl class="grid gap-2 text-sm">
                <div v-for="row in summary" :key="row.label">
                    <dt class="font-medium">{{ $t(row.label) }}</dt>
                    <dd>
                        {{
                            $t(
                                ':cpu vCPU, :memory MiB RAM, :disk GiB disk, :ipv4 IPv4, :ipv6 IPv6',
                                row.values,
                            )
                        }}
                    </dd>
                </div>
            </dl>
            <p v-if="checking" role="status" class="text-sm">
                {{ $t('Checking available resources…') }}
            </p>
            <p
                v-if="previewFailed"
                role="alert"
                class="text-sm text-destructive"
            >
                {{
                    $t(
                        'Could not check resources. Close this window and try again.',
                    )
                }}
            </p>
            <div v-if="capacity" class="grid gap-2 text-sm">
                <p v-if="capacity.ipv4Fits !== null">
                    {{
                        $t(
                            ':addresses free IPv4 addresses, :placeable in pools with suitable placement. Up to :servers servers in allocation order.',
                            {
                                addresses: String(capacity.ipv4Free),
                                placeable: String(capacity.ipv4Placeable),
                                servers: String(capacity.ipv4Fits),
                            },
                        )
                    }}
                </p>
                <p
                    v-if="
                        capacity.ipv6Fits !== null &&
                        capacity.ipv6Fits < Number(form.quantity)
                    "
                >
                    {{
                        $t(
                            'Available IPv6 addresses are sufficient for :servers servers.',
                            { servers: String(capacity.ipv6Fits) },
                        )
                    }}
                </p>
                <p v-if="resources?.ipv6 && capacity.ipv6Fits === null">
                    {{ $t('This location has no matching IPv6 pool.') }}
                </p>
                <p :class="{ 'text-destructive': capacity.placementProblem }">
                    {{
                        capacity.placementProblem ??
                        $t(
                            'A suitable node and storage are currently available for the next server.',
                        )
                    }}
                </p>
            </div>
        </FormDialog>

        <section v-if="recent.length" class="grid gap-2">
            <h2 class="font-medium">{{ $t('Recent bulk installations') }}</h2>
            <ul class="divide-y rounded-md border">
                <li v-for="batch in recent" :key="batch.uuid">
                    <Link
                        :href="show(batch.uuid)"
                        class="flex flex-wrap justify-between gap-2 p-3 text-sm hover:underline"
                    >
                        {{
                            $t(':count servers requested', {
                                count: String(batch.quantity),
                            })
                        }}
                        <time
                            v-if="batch.createdAt"
                            :datetime="batch.createdAt"
                            >{{
                                new Date(batch.createdAt).toLocaleString()
                            }}</time
                        >
                    </Link>
                </li>
            </ul>
        </section>
    </div>
</template>
