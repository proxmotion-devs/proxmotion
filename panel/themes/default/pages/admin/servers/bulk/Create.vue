<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as locationSettings } from '@/routes/admin/locations';
import { preview, show, store } from '@/routes/admin/server-batches';
import { index } from '@/routes/admin/servers';

const resourceFields = [
    { key: 'cpu_cores', label: 'vCPU', min: 1, max: 512, initial: 1 },
    {
        key: 'memory_mib',
        label: 'Memory (MiB)',
        min: 128,
        max: 4194304,
        initial: 1024,
    },
    { key: 'disk_gib', label: 'Disk (GiB)', min: 1, max: 65536, initial: 20 },
    { key: 'ipv4_count', label: 'IPv4 addresses', min: 0, max: 64, initial: 1 },
    { key: 'ipv6_count', label: 'IPv6 addresses', min: 0, max: 64, initial: 0 },
] as const;
type ResourceField = (typeof resourceFields)[number]['key'];

type Option = { value: string; label: string };
type Capacity = {
    ipv4Free: number;
    ipv4Placeable: number;
    ipv4Fits: number | null;
    ipv6Free: number | null;
    ipv6Fits: number | null;
    placementProblem: string | null;
};
type PackageOption = Option & {
    networks: string[];
    templates: string[];
    cpu: number;
    memory: number;
    disk: number;
    ipv4: number;
    ipv6: number;
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: 'Bulk create servers' },
        ],
    },
});

const props = defineProps<{
    requestUuid: string;
    maxQuantity: number;
    locations: (Option & { disabled: boolean })[];
    packages: PackageOption[];
    templates: Option[];
    recent: { uuid: string; quantity: number; createdAt: string | null }[];
    initial: Partial<
        Record<
            | 'location'
            | 'package'
            | 'os_template'
            | 'network_model'
            | 'resource_mode'
            | ResourceField,
            string
        >
    >;
}>();

const initialCustom = props.initial.resource_mode === 'custom';
const customNetworks = ['bridged', 'routed'];
const initialPackage = props.packages.find(
    ({ value }) => value === props.initial.package,
);
const initialTemplate = props.templates.find(
    ({ value }) => value === props.initial.os_template,
);
const initialNetworks = initialCustom
    ? customNetworks
    : (initialPackage?.networks ?? []);
const initialResources = Object.fromEntries(
    resourceFields.map(({ key, initial }) => [
        key,
        Number(props.initial[key] ?? initial),
    ]),
) as Record<ResourceField, number | string>;
const form = useForm({
    ...initialResources,
    resource_mode: (initialCustom ? 'custom' : 'package') as
        | 'custom'
        | 'package',
    request_uuid: props.requestUuid,
    location:
        props.locations.find(
            ({ value, disabled }) =>
                !disabled && value === props.initial.location,
        )?.value ?? null,
    package: initialPackage?.value ?? null,
    os_template:
        initialTemplate &&
        (initialCustom ||
            !initialPackage?.templates.length ||
            initialPackage.templates.includes(initialTemplate.value))
            ? initialTemplate.value
            : null,
    network_model:
        initialNetworks.find(
            (value) => value === props.initial.network_model,
        ) ??
        initialNetworks[0] ??
        null,
    quantity: 2 as number | string,
});

const locationOptions = computed(() =>
    props.locations.map((location) => ({
        ...location,
        label: location.disabled
            ? trans(':location — hostname template missing', {
                  location: location.label,
              })
            : location.label,
    })),
);

const custom = computed(() => form.resource_mode === 'custom');
const selected = computed(() =>
    custom.value
        ? undefined
        : props.packages.find((pkg) => pkg.value === form.package),
);
const resources = computed(() =>
    custom.value
        ? {
              cpu: Number(form.cpu_cores),
              memory: Number(form.memory_mib),
              disk: Number(form.disk_gib) * 1024,
              ipv4: Number(form.ipv4_count),
              ipv6: Number(form.ipv6_count),
          }
        : selected.value,
);
const summary = computed(() => {
    const spec = resources.value;
    if (!spec) {
        return [];
    }
    return [
        { label: 'Per server', quantity: 1 },
        { label: 'Batch total', quantity: Number(form.quantity) },
    ].map(({ label, quantity }) => ({
        label,
        values: {
            cpu: String(spec.cpu * quantity),
            memory: String(spec.memory * quantity),
            disk: String((spec.disk * quantity) / 1024),
            ipv4: String(spec.ipv4 * quantity),
            ipv6: String(spec.ipv6 * quantity),
        },
    }));
});
const templates = computed(() =>
    props.templates.filter(
        (template) =>
            !selected.value?.templates.length ||
            selected.value.templates.includes(template.value),
    ),
);
const networks = computed(() =>
    (custom.value ? customNetworks : (selected.value?.networks ?? [])).map(
        (value) => ({
            value,
            label: trans(
                value === 'bridged'
                    ? 'Bridged public IP'
                    : 'Routed / failover IP',
            ),
        }),
    ),
);

watch([custom, selected], () => {
    form.clearErrors();
    if (!templates.value.some(({ value }) => value === form.os_template)) {
        form.os_template = null;
    }
    if (!networks.value.some(({ value }) => value === form.network_model)) {
        form.network_model = networks.value[0]?.value ?? null;
    }
});

const validQuantity = computed(() => {
    const quantity = Number(form.quantity);
    return (
        Number.isInteger(quantity) &&
        quantity >= 2 &&
        quantity <= props.maxQuantity
    );
});

const reviewOpen = ref(false);
const capacity = ref<Capacity | null>(null);
const checking = ref(false);
const previewFailed = ref(false);
const partial = computed(
    () =>
        capacity.value !== null &&
        (capacity.value.placementProblem !== null ||
            (capacity.value.ipv4Fits !== null &&
                capacity.value.ipv4Fits < Number(form.quantity)) ||
            (capacity.value.ipv6Fits !== null &&
                capacity.value.ipv6Fits < Number(form.quantity))),
);
const canReview = computed(
    () =>
        !form.processing &&
        !checking.value &&
        form.location &&
        (custom.value || form.package) &&
        form.os_template &&
        form.network_model &&
        validQuantity.value,
);
const review = async () => {
    if (!canReview.value) {
        return;
    }

    form.clearErrors();
    capacity.value = null;
    previewFailed.value = false;
    checking.value = true;
    reviewOpen.value = true;

    try {
        const response = await fetch(preview({ query: form.data() }).url, {
            headers: { Accept: 'application/json' },
        });
        if (response.status === 422) {
            const { errors } = (await response.json()) as {
                errors: Partial<
                    Record<keyof ReturnType<typeof form.data>, string[]>
                >;
            };
            form.setError(
                Object.fromEntries(
                    Object.entries(errors).map(([field, messages]) => [
                        field,
                        messages[0],
                    ]),
                ),
            );
            reviewOpen.value = false;
            return;
        }
        if (!response.ok) {
            throw new Error();
        }
        capacity.value = (await response.json()) as Capacity;
    } catch {
        previewFailed.value = true;
    } finally {
        checking.value = false;
    }
};
const submit = () => {
    if (!canReview.value || !capacity.value) {
        return;
    }

    reviewOpen.value = false;
    form.post(store().url);
};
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
