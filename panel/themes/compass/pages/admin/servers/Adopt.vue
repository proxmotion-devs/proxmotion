<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import {
    screenLinks,
    useServerAdoption,
    type ServerAdoptionProps,
    useFormatters,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerAdoptionProps>();
const ui = reactive(useServerAdoption(props));
const { form } = ui;
const { formatBytes } = useFormatters();
</script>
<template>
    <Head :title="$t('Adopt existing VM')" />
    <section class="grid gap-4">
        <Link :href="screenLinks.servers()">{{ $t('Servers') }}</Link>
        <h1>{{ $t('Adopt existing VM') }}</h1>
        <label
            >{{ $t('Cluster')
            }}<select
                v-model="ui.selectedCluster"
                @change="ui.chooseCluster(ui.selectedCluster)"
            >
                <option :value="null">—</option>
                <option v-for="c in clusters" :key="c.value" :value="c.value">
                    {{ c.label }}
                </option>
            </select></label
        >
        <p role="alert" v-if="error">{{ error }}</p>
        <p v-else-if="cluster && !candidates.length">
            {{ $t('No unmanaged VMs found.') }}
        </p>
        <article
            v-for="vm in candidates"
            :key="vm.vmid"
            class="flex flex-wrap gap-3"
        >
            <strong>{{ vm.name }} · VMID {{ vm.vmid }}</strong
            ><span
                >{{ vm.node }} · {{ vm.status }} · {{ vm.cpus }} vCPU ·
                {{ formatBytes(vm.memory_bytes) }} ·
                {{ formatBytes(vm.disk_bytes) }}</span
            >
            <span v-if="vm.lock">{{
                $t('Locked (:lock)', { lock: vm.lock })
            }}</span>
            <button :disabled="!ui.canAdopt(vm)" @click="ui.openAdopt(vm)">
                {{ $t('Adopt') }}
            </button>
        </article>
        <form
            v-if="ui.dialogOpen && ui.candidate"
            class="grid gap-3 border p-4"
            @submit.prevent="ui.submit"
        >
            <h2>{{ ui.candidate.name }} · VMID {{ ui.candidate.vmid }}</h2>
            <label
                >{{ $t('Billing system')
                }}<select v-model="form.billing_system">
                    <option
                        v-for="o in ui.billingSystemOptions"
                        :key="o.value"
                        :value="o.value"
                        :disabled="'disabled' in o && !!o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            ><label
                >{{ $t('Billing service ID')
                }}<input v-model="form.external_id" /></label
            ><label
                >{{ $t('Billing client ID')
                }}<input v-model="form.external_client_id" /></label
            ><label
                >{{ $t('Package')
                }}<select v-model="form.package">
                    <option
                        v-for="o in ui.packageOptions"
                        :key="o.value"
                        :value="o.value"
                        :disabled="'disabled' in o && !!o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            ><label
                >{{ $t('Network model')
                }}<select v-model="form.network_model">
                    <option
                        v-for="o in ui.modelOptions"
                        :key="o.value"
                        :value="o.value"
                        :disabled="'disabled' in o && !!o.disabled"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('IP addresses the VM already uses')
                }}<input v-model="ui.addressFilter"
            /></label>
            <label v-for="a in ui.filteredAddresses" :key="a.value"
                ><input
                    type="checkbox"
                    v-model="form.addresses"
                    :value="a.value"
                />{{ a.label }}</label
            >
            <p v-for="(message, key) in form.errors" :key="key" role="alert">
                {{ message }}
            </p>
            <button :disabled="form.processing">{{ $t('Adopt') }}</button
            ><button type="button" @click="ui.dialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
        <h2 v-if="outside.length">{{ $t('Outside the resource pool') }}</h2>
        <article
            v-for="vm in outside"
            :key="vm.vmid"
            class="flex flex-wrap gap-3"
        >
            {{ vm.name }} · {{ vm.type }} · VMID {{ vm.vmid }} · {{ vm.node }} ·
            {{ vm.pool }}
            <span v-if="vm.lock">{{
                $t('Locked (:lock)', { lock: vm.lock })
            }}</span>
            <span v-if="vm.pool_move?.state === 'pending'">{{
                $t('Queued')
            }}</span>
            <p v-if="vm.pool_move?.error" role="alert">
                {{ vm.pool_move.error }}
            </p>
            <button v-if="ui.canMove(vm)" @click="ui.openPoolMove(vm)">
                {{ $t('Add to pool') }}
            </button>
        </article>
        <form
            v-if="ui.poolDialogOpen && ui.poolCandidate"
            @submit.prevent="ui.submitPoolMove"
        >
            <strong
                >{{ ui.poolCandidate.name }} · VMID
                {{ ui.poolCandidate.vmid }}</strong
            >
            <p>
                {{
                    $t(
                        'The VM is added to the resource pool :pool on Proxmox. Nothing else changes: it keeps running, and it is not managed until you adopt it.',
                        { pool: ui.pool ?? '' },
                    )
                }}
            </p>
            <p
                v-for="(message, key) in ui.poolForm.errors"
                :key="key"
                role="alert"
            >
                {{ message }}
            </p>
            <button :disabled="ui.poolForm.processing">
                {{ $t('Add to pool') }}
            </button>
            <button type="button" @click="ui.poolDialogOpen = false">
                {{ $t('Cancel') }}
            </button>
        </form>
    </section>
</template>
