<script setup lang="ts">
import {
    screenLinks,
    WIZARD_STEPS,
    catalogLinks,
    useServerCreate,
    type ServerCreateProps as Props,
} from '@proxmotion/theme-sdk';
import { Head, Link } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import FormField from '@/components/admin/FormField.vue';
import Notice from '@/components/admin/Notice.vue';
import OsIcon from '@/components/admin/OsIcon.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Heading from '@/components/Heading.vue';
import CapacityNote from '@/components/servers/CapacityNote.vue';
import Ipv4Fields from '@/components/servers/Ipv4Fields.vue';
import OrderedAppFields from '@/components/servers/OrderedAppFields.vue';
import PackageFields from '@/components/servers/PackageFields.vue';
import PlacementFields from '@/components/servers/PlacementFields.vue';
import ResourceFields from '@/components/servers/ResourceFields.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: screenLinks.servers() },
            { title: 'Create server', href: screenLinks.createServer() },
        ],
    },
});

const props = defineProps<Props>();
const {
    form,
    lxc,
    lxcTemplates,
    templatesLoading,
    templatesFailed,
    reloadTemplates,
    nodes,
    errors,
    step,
    reached,
    last,
    custom,
    modes,
    hostnameTemplate,
    generatedHostname,
    allowedOsTemplates,
    osIcon,
    modelOptions,
    size,
    ipv4Count,
    billingSystemOptions,
    testServer,
    missing,
    complete,
    missingForNext,
    stepHeading,
    go,
    summary,
    submit,
} = useServerCreate(props);
</script>

<template>
    <Head title="Create server" />

    <div class="flex max-w-3xl flex-col gap-6 p-4">
        <Heading
            title="Create server"
            description="Create a server from a package, or with custom resources in a placement group or on a node you choose. Creation continues in the background."
        />

        <p
            v-if="missing"
            class="rounded-lg border border-dashed p-4 text-sm text-muted-foreground"
        >
            {{ $t('You need at least one location and active OS template.') }}
        </p>

        <ol class="flex flex-wrap gap-2" data-test="wizard-steps">
            <li v-for="(item, number) in WIZARD_STEPS" :key="item.key">
                <button
                    type="button"
                    class="flex h-8 items-center gap-2 rounded-md border px-3 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50"
                    :class="
                        number === step
                            ? 'border-foreground font-medium text-foreground'
                            : 'bg-background text-muted-foreground enabled:hover:text-foreground'
                    "
                    :disabled="number > reached"
                    :aria-current="number === step ? 'step' : undefined"
                    @click="go(number)"
                >
                    <Check
                        v-if="number < reached && number !== step"
                        class="h-3.5 w-3.5"
                    />
                    <span v-else class="tabular-nums">{{ number + 1 }}</span>
                    {{ $t(item.title) }}
                </button>
            </li>
        </ol>

        <form class="grid gap-4" @submit.prevent="submit">
            <h2
                ref="stepHeading"
                class="sr-only"
                tabindex="-1"
                data-test="wizard-step-heading"
            >
                {{
                    $t('Step :number of :total: :title', {
                        number: String(step + 1),
                        total: String(WIZARD_STEPS.length),
                        title: $t(WIZARD_STEPS[step].title),
                    })
                }}
            </h2>
            <template v-if="step === 0">
                <label class="flex items-center gap-2">
                    <input v-model="lxc" type="checkbox" />
                    {{ $t('Create an LXC container') }}
                </label>
                <FormField
                    v-if="!lxc"
                    label="Server type"
                    for="resource_mode"
                    :error="errors.resource_mode"
                    hint="A package server gets the package's resources and is placed like a billing order. A custom server gets the resources you enter, in a placement group or on a node you choose."
                >
                    <NativeSelect
                        id="resource_mode"
                        v-model="form.resource_mode"
                        :options="
                            packages.length > 0
                                ? modes
                                : modes.filter(
                                      (mode) => mode.value === 'custom',
                                  )
                        "
                    />
                </FormField>
                <FormField
                    label="Location"
                    for="location"
                    :error="errors.location"
                >
                    <NativeSelect
                        id="location"
                        v-model="form.location"
                        :options="locations"
                    />
                </FormField>
            </template>

            <template v-else-if="step === 1 && !custom">
                <PackageFields
                    v-model:package="form.package"
                    :packages="packages"
                    :groups="placementGroups"
                    :nodes="nodes"
                    :location="form.location"
                    :errors="errors"
                />
            </template>

            <template v-else-if="step === 1">
                <ResourceFields
                    v-model:values="form.resources"
                    :container="lxc"
                    :errors="errors"
                />
                <PlacementFields
                    v-model:placement="form.placement"
                    v-model:group="form.placement_group"
                    v-model:node="form.node"
                    v-model:storage="form.storage"
                    :nodes="nodes"
                    :groups="lxc ? [] : placementGroups"
                    :node-only="lxc"
                    :location="form.location"
                    :errors="errors"
                />
                <CapacityNote
                    :nodes="nodes"
                    :groups="placementGroups"
                    :placement="form.placement"
                    :group="form.placement_group"
                    :node="form.node"
                    :storage="form.storage"
                    :size="size"
                />
            </template>

            <template v-else-if="step === 2">
                <FormField
                    v-if="!lxc"
                    label="Operating system"
                    for="os_template"
                    :error="errors.os_template"
                >
                    <div class="flex items-center gap-2">
                        <OsIcon :icon="osIcon" class="size-7" />
                        <NativeSelect
                            id="os_template"
                            v-model="form.os_template"
                            class="flex-1"
                            :options="allowedOsTemplates"
                        />
                    </div>
                </FormField>
                <FormField
                    v-if="lxc"
                    label="LXC template"
                    for="lxc_template"
                    :error="errors.lxc_template"
                    hint="Only container templates available on the chosen node are listed."
                >
                    <NativeSelect
                        id="lxc_template"
                        v-model="form.lxc_template"
                        :options="lxcTemplates"
                        :disabled="lxcTemplates.length === 0"
                        :placeholder="
                            templatesLoading
                                ? 'Loading LXC templates…'
                                : 'Choose an LXC template.'
                        "
                    />
                    <p v-if="templatesFailed" class="text-sm text-destructive">
                        {{ $t('Could not load LXC templates for this node.') }}
                        <Button
                            type="button"
                            variant="link"
                            @click="reloadTemplates++"
                            >{{ $t('Retry') }}</Button
                        >
                    </p>
                    <p
                        v-else-if="
                            !templatesLoading && lxcTemplates.length === 0
                        "
                        class="text-sm text-muted-foreground"
                    >
                        {{
                            $t(
                                'No active LXC templates are available on this node.',
                            )
                        }}
                        <Link
                            :href="catalogLinks.templates('lxc')"
                            target="_blank"
                            class="underline"
                        >
                            {{ $t('LXC templates') }}
                        </Link>
                    </p>
                </FormField>
                <OrderedAppFields
                    v-else
                    v-model:app="form.app"
                    v-model:inputs="form.app_inputs"
                    :options="apps"
                    :os-template="form.os_template"
                    :errors="errors"
                />
            </template>

            <template v-else-if="step === 3">
                <FormField
                    label="Network model"
                    for="network_model"
                    :error="errors.network_model"
                >
                    <NativeSelect
                        id="network_model"
                        v-model="form.network_model"
                        :options="modelOptions"
                    />
                </FormField>
                <Ipv4Fields
                    v-model:pool="form.ipv4_pool"
                    v-model:addresses="form.ipv4_addresses"
                    :pools="ipv4Pools"
                    :location="form.location"
                    :network-model="form.network_model"
                    :count="ipv4Count"
                    :errors="errors"
                />
            </template>

            <template v-else-if="step === 4">
                <FormField
                    label="Hostname"
                    for="hostname"
                    :error="errors.hostname"
                >
                    <Input
                        id="hostname"
                        v-model="form.hostname"
                        :required="hostnameTemplate === ''"
                        class="font-mono"
                        :placeholder="generatedHostname || 'web1.example.com'"
                    />
                    <p
                        v-if="hostnameTemplate !== ''"
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            $t(
                                'Leave empty to name the server from the location template :template, e.g. :example. Its primary addresses then get this name as PTR.',
                                {
                                    template: hostnameTemplate,
                                    example: generatedHostname,
                                },
                            )
                        }}
                    </p>
                </FormField>
                <FormField
                    label="Root password"
                    for="root_password"
                    :error="errors.root_password"
                    hint="Leave empty to generate a random password. At least 12 characters."
                >
                    <Input
                        id="root_password"
                        v-model="form.root_password"
                        type="password"
                        autocomplete="new-password"
                    />
                </FormField>
                <FormField
                    label="SSH public keys"
                    for="ssh_keys"
                    :error="errors.ssh_keys"
                    hint="Optional. One key per line."
                >
                    <textarea
                        id="ssh_keys"
                        v-model="form.ssh_keys"
                        rows="3"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                        placeholder="ssh-ed25519 AAAA… user@host"
                    />
                </FormField>
                <Notice v-if="testServer" data-test="test-server-note">
                    {{
                        $t(
                            'The chosen OS template is inactive, so this becomes a test server without a billing system. Activate the template to offer it to customers.',
                        )
                    }}
                </Notice>
                <template v-else-if="!lxc">
                    <FormField
                        label="Billing system"
                        for="billing_system"
                        :error="errors.billing_system"
                        hint="Needed for billing IDs. Only this billing system's API tokens can manage the server."
                    >
                        <NativeSelect
                            id="billing_system"
                            v-model="form.billing_system"
                            :options="billingSystemOptions"
                        />
                    </FormField>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label="Billing service ID"
                            for="external_id"
                            :error="errors.external_id"
                            hint="Optional. The service ID in your billing system."
                        >
                            <Input
                                id="external_id"
                                v-model="form.external_id"
                                autocomplete="off"
                            />
                        </FormField>
                        <FormField
                            label="Billing client ID"
                            for="external_client_id"
                            :error="errors.external_client_id"
                            hint="Optional. The customer's ID in your billing system."
                        >
                            <Input
                                id="external_client_id"
                                v-model="form.external_client_id"
                                autocomplete="off"
                            />
                        </FormField>
                    </div>
                </template>
            </template>

            <template v-else>
                <InputError :message="errors.server" />
                <dl
                    class="divide-y rounded-lg border text-sm"
                    data-test="review"
                >
                    <div
                        v-for="[label, value] in summary"
                        :key="label"
                        class="grid gap-1 px-4 py-2 sm:grid-cols-3"
                    >
                        <dt class="text-muted-foreground">{{ label }}</dt>
                        <dd class="sm:col-span-2">{{ value }}</dd>
                    </div>
                </dl>
                <CapacityNote
                    v-if="custom"
                    :nodes="nodes"
                    :groups="placementGroups"
                    :placement="form.placement"
                    :group="form.placement_group"
                    :node="form.node"
                    :storage="form.storage"
                    :size="size"
                />
            </template>

            <div class="flex items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="outline"
                    :disabled="step === 0"
                    @click="step--"
                >
                    {{ $t('Back') }}
                </Button>
                <div
                    v-if="step < last"
                    class="flex flex-wrap items-center justify-end gap-x-3 gap-y-1"
                >
                    <p
                        v-if="missingForNext"
                        class="text-xs text-muted-foreground"
                        data-test="wizard-next-reason"
                    >
                        {{ $t(missingForNext) }}
                    </p>
                    <Button type="submit" :disabled="!complete[step]">
                        {{ $t('Next') }}
                    </Button>
                </div>
                <Button
                    v-else
                    type="submit"
                    :disabled="form.processing || missing"
                >
                    <Spinner v-if="form.processing" />
                    {{ $t('Create server') }}
                </Button>
            </div>
        </form>
    </div>
</template>
