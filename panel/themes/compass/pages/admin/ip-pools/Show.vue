<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import {
    type IpPoolDetailsProps,
    useIpPoolDetails,
    networkRemoval,
    useLocale,
    screenLinks,
    useIpPoolEditor,
    usePagination,
} from '@proxmotion/theme-sdk';

const props = defineProps<IpPoolDetailsProps>();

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
    locations,
    editOpen: dialogOpen,
    modelLabel,
    free,
    searchText,
    runSearch,
    selected,
    allSelected,
    toggleAll,
    toggleOne,
    runBulk,
    bulkPending,
    addOpen,
    openAdd,
    addForm,
    submitAdd,
    keepOpen,
    openKeep,
    keepForm,
    submitKeep,
    editAddressOpen,
    editAddress,
    editingAddress,
    addressForm,
    submitAddress,
    removeAddress,
    exportHref,
    markApplied,
} = useIpPoolDetails(props);
const { form, submit, locationOptions, modelOptions, versionOptions } =
    useIpPoolEditor(
        {
            get pool() {
                return props.pool;
            },
            get locations() {
                return locations.value;
            },
            get dnsProviders() {
                return props.dnsProviders;
            },
        },
        dialogOpen,
    );
const { previous, next, pages } = usePagination(() => props.addresses);
</script>
<template>
    <Head :title="pool.name" />
    <section class="compass-panel grid gap-4" data-compass="ip-pools/Show">
        <h1>{{ pool.name }}</h1>
        <p>
            {{ pool.network }} · {{ $t(modelLabel) }} ·
            {{ pool.location.name }} · {{ pool.bridge }} · {{ pool.gateway }}
        </p>
        <p>
            {{ $t('Free') }} {{ free }} · {{ $t('Assigned') }}
            {{ counts.assigned }} · {{ $t('Reserved') }} {{ counts.reserved }}
        </p>
        <p v-for="(reason, ip) in props.protected" :key="ip">
            {{ ip }} · {{ $t(reason) }}
        </p>
        <button @click="dialogOpen = true">{{ $t('Edit') }}</button
        ><button
            :disabled="removing || counts.assigned > 0"
            @click="
                confirmRemoval(pool.name, (done) =>
                    remove.pool(pool.uuid, done),
                )
            "
        >
            {{ $t('Delete') }}
        </button>
        <form v-if="dialogOpen" class="grid gap-3" @submit.prevent="submit">
            <label
                >{{ $t('Name')
                }}<input v-model="form.name" type="text" required
            /></label>
            <label
                >{{ $t('Location')
                }}<select v-model="form.location" disabled>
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
                }}<select v-model="form.version" disabled>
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
                }}<input v-model="form.network" type="text" disabled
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
        <button @click="openAdd">{{ $t('Add addresses') }}</button>
        <form v-if="addOpen" @submit.prevent="submitAdd">
            <label
                >{{ $t('Addresses')
                }}<textarea v-model="addForm.addresses" required />
            </label>
            <p v-for="(msg, key) in addForm.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="addForm.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="addForm.processing"
                @click="addOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <button @click="openKeep">
            {{ $t('Keep only listed addresses') }}
        </button>
        <form v-if="keepOpen" @submit.prevent="submitKeep">
            <p>
                {{
                    $t(
                        'Paste the addresses that belong to you. Every other unassigned address of this pool is deleted. Addresses assigned to servers are always kept.',
                    )
                }}
            </p>
            <label
                >{{ $t('Addresses to keep')
                }}<textarea required v-model="keepForm.addresses" />
            </label>
            <p v-for="(msg, key) in keepForm.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="keepForm.processing">
                {{ $t('Delete the others') }}</button
            ><button
                type="button"
                :disabled="keepForm.processing"
                @click="keepOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <aside>
            {{ $t('Reverse DNS') }} · {{ rdns.provider }}
            {{ pool.reverse_zone }} ·
            {{ $t(':count pending', { count: String(rdns.pending) }) }}
            <a v-if="exportHref" :href="exportHref" download>{{
                $t('Export CSV')
            }}</a
            ><button v-if="exportHref && rdns.pending" @click="markApplied">
                {{ $t('Mark all as applied') }}
            </button>
        </aside>
        <form @submit.prevent="runSearch">
            <input
                type="search"
                v-model="searchText"
                :aria-label="$t('Search address or note')"
            /><button>{{ $t('Search') }}</button>
        </form>
        <label
            ><input
                type="checkbox"
                :checked="allSelected"
                @change="toggleAll(($event.target as HTMLInputElement).checked)"
            />{{ $t('Select all on this page') }}</label
        >
        <div v-if="selected.length">
            <button :disabled="bulkPending" @click="runBulk('reserve')">
                {{ $t('Reserve') }}</button
            ><button :disabled="bulkPending" @click="runBulk('unreserve')">
                {{ $t('Unreserve') }}</button
            ><button :disabled="bulkPending" @click="runBulk('delete')">
                {{ $t('Delete') }}
            </button>
        </div>
        <article v-for="a in addresses.data" :key="a.id">
            <label
                ><input
                    type="checkbox"
                    :checked="selected.includes(a.id)"
                    @change="
                        toggleOne(
                            a.id,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />{{ a.address }}</label
            >
            <Link
                v-if="a.server"
                :href="screenLinks.showServer(a.server.uuid)"
                >{{ a.server.hostname }}</Link
            ><span v-else>{{ $t(a.is_reserved ? 'Reserved' : 'Free') }}</span> ·
            {{ a.mac_address ?? a.server?.mac_address }} {{ a.notes }}
            {{ a.ptr }} {{ a.ptr_pending ? $t('pending') : '' }}
            <button @click="editAddress(a)">{{ $t('Edit') }}</button
            ><button
                v-if="!a.server"
                :disabled="removing"
                @click="
                    confirmRemoval(a.address, (done) => removeAddress(a, done))
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form v-if="editAddressOpen" @submit.prevent="submitAddress">
            <h2>{{ editingAddress?.address }}</h2>
            <p v-if="editingAddress?.server">
                {{ $t('Assigned') }} ·
                <Link
                    :href="screenLinks.showServer(editingAddress.server.uuid)"
                    >{{ editingAddress.server.hostname }}</Link
                >
                ·
                {{
                    $t(
                        'It stays on this server. Reserving it only keeps it from new servers once it is released.',
                    )
                }}
            </p>
            <label
                ><input type="checkbox" v-model="addressForm.is_reserved" />{{
                    $t('Reserved (never assigned to new servers)')
                }}</label
            ><label
                >{{ $t('MAC address')
                }}<input
                    v-model="addressForm.mac_address"
                    :placeholder="
                        editingAddress?.server?.mac_address ?? undefined
                    " /></label
            ><label
                >{{ $t('Notes') }}<input v-model="addressForm.notes"
            /></label>
            <p v-for="(msg, key) in addressForm.errors" :key="key" role="alert">
                {{ msg }}
            </p>
            <button :disabled="addressForm.processing">{{ $t('Save') }}</button
            ><button
                type="button"
                :disabled="addressForm.processing"
                @click="editAddressOpen = false"
            >
                {{ $t('Cancel') }}
            </button>
        </form>
        <nav>
            <Link v-if="previous.url" :href="previous.url">{{
                $t(previous.label)
            }}</Link
            ><template v-for="(p, i) in pages" :key="i"
                ><Link v-if="p.url" :href="p.url">{{ p.label }}</Link
                ><span v-else>{{ p.label }}</span></template
            ><Link v-if="next.url" :href="next.url">{{ $t(next.label) }}</Link>
        </nav>
    </section>
</template>
