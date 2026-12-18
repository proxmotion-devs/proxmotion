<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useServerBatchCreate,
    type ServerBatchCreateProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerBatchCreateProps>();
const {
    form,
    locationOptions,
    custom,
    resourceFields,
    templates: eligible,
    networks,
    canReview,
    review,
    reviewOpen,
    summary,
    capacity,
    checking,
    previewFailed,
    partial,
    submit,
    resources,
} = useServerBatchCreate(props);
</script>
<template>
    <Head :title="$t('Bulk create servers')" />
    <section class="grid gap-4">
        <h1>{{ $t('Bulk create servers') }}</h1>
        <form
            v-if="!reviewOpen"
            class="grid gap-3 md:grid-cols-2"
            @submit.prevent="review"
        >
            <label
                >{{ $t('Location')
                }}<select required v-model="form.location">
                    <option :value="null" disabled>—</option>
                    <option
                        v-for="o in locationOptions"
                        :key="o.value"
                        :value="o.value"
                        :disabled="o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <Link :href="screenLinks.locations()">{{
                $t('Location settings')
            }}</Link>
            <label
                >{{ $t('Resources')
                }}<select v-model="form.resource_mode">
                    <option value="package">{{ $t('Package') }}</option>
                    <option value="custom">{{ $t('Custom resources') }}</option>
                </select></label
            >
            <template v-if="custom"
                ><label v-for="field in resourceFields" :key="field.key"
                    >{{ $t(field.label)
                    }}<input
                        required
                        type="number"
                        :min="field.min"
                        :max="field.max"
                        v-model.number="form[field.key]" /></label
            ></template>
            <template v-else
                ><label
                    >{{ $t('Package')
                    }}<select required v-model="form.package">
                        <option :value="null" disabled>—</option>
                        <option
                            v-for="o in packages"
                            :key="o.value"
                            :value="o.value"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                ></template
            >
            <label
                >{{ $t('OS template')
                }}<select required v-model="form.os_template">
                    <option :value="null" disabled>—</option>
                    <option
                        v-for="o in eligible"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Network model')
                }}<select required v-model="form.network_model">
                    <option :value="null" disabled>—</option>
                    <option
                        v-for="o in networks"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Number of servers')
                }}<input
                    type="number"
                    min="2"
                    :max="maxQuantity"
                    required
                    v-model.number="form.quantity"
            /></label>
            <p v-for="(error, key) in form.errors" :key="key" role="alert">
                {{ error }}
            </p>
            <button :disabled="!canReview">
                {{ $t('Review installation') }}</button
            ><Link :href="screenLinks.servers()">{{ $t('Cancel') }}</Link>
        </form>
        <form v-else class="grid gap-3 border p-4" @submit.prevent="submit">
            <h2>{{ $t('Requested resources') }}</h2>
            <p v-for="row in summary" :key="row.label">
                <strong>{{ $t(row.label) }}</strong> ·
                {{
                    $t(
                        ':cpu vCPU, :memory MiB RAM, :disk GiB disk, :ipv4 IPv4, :ipv6 IPv6',
                        row.values,
                    )
                }}
            </p>
            <p v-if="checking" role="status">
                {{ $t('Checking available resources…') }}
            </p>
            <p v-if="previewFailed" role="alert">
                {{
                    $t(
                        'Could not check resources. Close this window and try again.',
                    )
                }}
            </p>
            <template v-if="capacity">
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
                <p v-if="capacity.ipv6Fits !== null">
                    {{
                        $t(
                            'Available IPv6 addresses are sufficient for :servers servers.',
                            { servers: String(capacity.ipv6Fits) },
                        )
                    }}
                </p>
                <p v-else-if="resources?.ipv6">
                    {{ $t('This location has no matching IPv6 pool.') }}
                </p>
                <p role="alert" v-if="capacity.placementProblem">
                    {{ capacity.placementProblem }}
                </p>
                <p>
                    {{
                        $t(
                            'Capacity and addresses are checked when each server is reserved.',
                        )
                    }}
                </p>
                <button :disabled="!canReview">
                    {{
                        $t(
                            partial
                                ? 'Allow partial installation'
                                : 'Queue installation',
                        )
                    }}
                </button></template
            >
            <button type="button" @click="reviewOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <h2 v-if="recent.length">{{ $t('Recent bulk installations') }}</h2>
        <Link
            v-for="batch in recent"
            :key="batch.uuid"
            :href="screenLinks.showBatch(batch.uuid)"
            >{{
                $t(':count servers requested', {
                    count: String(batch.quantity),
                })
            }}
            · {{ batch.createdAt }}</Link
        >
    </section>
</template>
