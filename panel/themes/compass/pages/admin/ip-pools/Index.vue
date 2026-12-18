<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    type IpPoolsProps,
    useIpPools,
    networkRemoval,
    useLocale,
    screenLinks,
    networkLinks,
    useIpPoolEditor,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'IP pools', href: screenLinks.ipPools() }],
    },
});
const props = defineProps<IpPoolsProps>();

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
const { dialogOpen, modelLabel } = useIpPools();
const {
    form,
    submit,
    locationOptions,
    modelOptions,
    versionOptions,
    addModeOptions,
} = useIpPoolEditor(
    {
        pool: null,
        get locations() {
            return props.locations;
        },
        get dnsProviders() {
            return props.dnsProviders;
        },
    },
    dialogOpen,
);
</script>
<template>
    <Head :title="$t('IP pools')" />
    <section class="compass-panel grid gap-4" data-compass="ip-pools/Index">
        <h1>{{ $t('IP pools') }}</h1>
        <Link :href="screenLinks.locations()">{{ $t('Locations') }}</Link
        ><button :disabled="!locations.length" @click="dialogOpen = true">
            {{ $t('Add IP pool') }}
        </button>
        <form v-if="dialogOpen" class="grid gap-3" @submit.prevent="submit">
            <label
                >{{ $t('Name')
                }}<input v-model="form.name" type="text" required
            /></label>
            <label
                >{{ $t('Location')
                }}<select v-model="form.location">
                    <option
                        v-for="o in locationOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('IP version')
                }}<select v-model="form.version">
                    <option
                        v-for="o in versionOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Network model')
                }}<select v-model="form.network_model">
                    <option
                        v-for="o in modelOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Network (CIDR)')
                }}<input v-model="form.network" type="text" required
            /></label>
            <label
                >{{ $t('Gateway')
                }}<input v-model="form.gateway" type="text" /></label
            ><label
                >{{ $t('Bridge')
                }}<input v-model="form.bridge" type="text" /></label
            ><label
                >{{ $t('VLAN tag')
                }}<input v-model.number="form.vlan_tag" type="number"
            /></label>
            <label
                >{{ $t('Nameservers') }}<textarea v-model="form.nameservers" />
            </label>
            <label
                ><input v-model="form.is_active" type="checkbox" />{{
                    $t('Active (used for new servers)')
                }}</label
            ><label
                ><input v-model="form.isolate_guests" type="checkbox" />{{
                    $t('Isolate servers from each other')
                }}</label
            >
            <label
                >{{ $t('Reverse DNS provider')
                }}<select v-model="form.dns_provider">
                    <option value="">{{ $t('Record only') }}</option>
                    <option
                        v-for="o in dnsProviders"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Reverse zone')
                }}<input v-model="form.reverse_zone" type="text" /></label
            ><label
                ><input v-model="form.rdns_require_forward" type="checkbox" />{{
                    $t(
                        'Only allow names that resolve to the address (forward-confirmed)',
                    )
                }}</label
            >
            <label
                >{{ $t('Which addresses should be added?')
                }}<select v-model="form.add_mode">
                    <option
                        v-for="o in addModeOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <p role="alert" v-if="form.add_mode === 'network'">
                {{
                    $t(
                        'Only choose this when the whole block is yours. Shared data-centre subnets contain other customers’ addresses.',
                    )
                }}
            </p>
            <label v-if="form.add_mode === 'list'"
                >{{ $t('Addresses')
                }}<textarea required v-model="form.addresses" />
            </label>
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
        <article v-for="p in pools" :key="p.uuid">
            <Link :href="networkLinks.ipPool(p.uuid)">{{ p.name }}</Link> ·
            {{ p.network }} · {{ p.location.name }} ·
            {{ $t(modelLabel(p.network_model)) }} · {{ p.assigned_count }} /
            {{ p.addresses_count }} · {{ $t('Reserved') }}
            {{ p.reserved_count }} ·
            {{ $t(p.is_active ? 'Active' : 'Inactive') }}
            <button
                :disabled="removing || !!p.assigned_count"
                @click="
                    confirmRemoval(p.name, (done) => remove.pool(p.uuid, done))
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
    </section>
</template>
