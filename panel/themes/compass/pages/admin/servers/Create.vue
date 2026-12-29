<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive, toRef } from 'vue';
import OsIcon from '../../../components/OsIcon.vue';
import {
    screenLinks,
    type ServerCreateProps,
    WIZARD_STEPS,
    useServerCreate,
    useServerPlacement,
    useServerIpv4,
    useOrderedApp,
} from '@proxmotion/theme-sdk';
const props = defineProps<ServerCreateProps>();
const wizard = useServerCreate(props);
const { stepHeading, form } = wizard;
const ui = reactive(wizard);
const place = reactive(
    useServerPlacement(
        {
            get nodes() {
                return ui.nodes;
            },
            get groups() {
                return ui.lxc ? [] : props.placementGroups;
            },
            get location() {
                return form.location;
            },
            get errors() {
                return ui.errors;
            },
        },
        toRef(form, 'placement'),
        toRef(form, 'placement_group'),
        toRef(form, 'node'),
        toRef(form, 'storage'),
    ),
);
const ip = reactive(
    useServerIpv4(
        {
            get pools() {
                return props.ipv4Pools;
            },
            get location() {
                return form.location;
            },
            get networkModel() {
                return form.network_model;
            },
            get count() {
                return ui.ipv4Count;
            },
            get errors() {
                return ui.errors;
            },
        },
        toRef(form, 'ipv4_pool'),
        toRef(form, 'ipv4_addresses'),
    ),
);
const appsUi = reactive(
    useOrderedApp(
        {
            get options() {
                return props.apps;
            },
            get osTemplate() {
                return form.os_template;
            },
            get errors() {
                return ui.errors;
            },
        },
        toRef(form, 'app'),
        toRef(form, 'app_inputs'),
    ),
);
</script>
<template>
    <Head :title="$t('Create server')" />
    <section class="grid gap-4">
        <h1>{{ $t('Create server') }}</h1>
        <nav class="flex flex-wrap gap-3">
            <button
                v-for="(s, n) in WIZARD_STEPS"
                :key="s.key"
                :disabled="n > ui.reached"
                @click="ui.go(n)"
            >
                {{ $t(s.title) }}
            </button>
        </nav>
        <h2 tabindex="-1" ref="stepHeading">
            {{ $t(WIZARD_STEPS[ui.step].title) }}
        </h2>
        <form @submit.prevent="ui.submit" class="grid gap-3">
            <template v-if="ui.step === 0">
                <label
                    ><input type="checkbox" v-model="ui.lxc" />{{
                        $t('Create an LXC container')
                    }}</label
                >
                <label v-if="!ui.lxc"
                    >{{ $t('Server type')
                    }}<select v-model="form.resource_mode">
                        <option
                            v-for="o in ui.modes"
                            :key="o.value"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                ><label
                    >{{ $t('Location')
                    }}<select v-model="form.location">
                        <option
                            v-for="o in locations"
                            :key="o.value"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                ></template
            >
            <template v-else-if="ui.step === 1">
                <template v-if="ui.custom">
                    <label
                        >{{ $t('vCPU cores')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.cpu_cores"
                    /></label>
                    <label
                        >{{ $t('Memory (MiB)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.memory_mib"
                    /></label>
                    <label
                        >{{ $t('Disk (GiB)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.disk_gib"
                    /></label>
                    <label
                        >{{ $t('Port speed (Mbps)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.port_speed_mbps"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('IPv4 addresses')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.ipv4_count"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('IPv6 addresses')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.ipv6_count"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Monthly traffic (GB)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.traffic_gb"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('CPU limit (cores)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.cpu_limit"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('CPU weight')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.cpu_units"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Disk speed (MB/s)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.disk_mb_s"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Disk operations (IOPS)')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.disk_iops"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Snapshots')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.snapshot_slots"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Backups')
                        }}<input
                            type="number"
                            min="0"
                            step="any"
                            v-model.number="form.resources.backup_slots"
                    /></label>
                    <label v-if="!ui.lxc"
                        >{{ $t('Placement')
                        }}<select v-model="form.placement">
                            <option
                                v-for="o in place.placements"
                                :key="o.value"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    >
                    <template v-if="form.placement === 'group'"
                        ><label
                            >{{ $t('Placement group')
                            }}<select v-model="form.placement_group">
                                <option
                                    v-for="o in place.groupOptions"
                                    :key="o.value"
                                    :value="o.value"
                                    :disabled="'disabled' in o && !!o.disabled"
                                >
                                    {{ o.label }}
                                </option>
                            </select></label
                        ></template
                    >
                    <template v-else
                        ><label
                            >{{ $t('Node')
                            }}<select v-model="form.node">
                                <option
                                    v-for="o in place.nodeOptions"
                                    :key="o.value"
                                    :value="o.value"
                                    :disabled="'disabled' in o && !!o.disabled"
                                >
                                    {{ o.label }}
                                </option>
                            </select></label
                        ><label
                            >{{ $t('Storage')
                            }}<select v-model="form.storage">
                                <option
                                    v-for="o in place.storageOptions"
                                    :key="o.value"
                                    :value="o.value"
                                    :disabled="'disabled' in o && !!o.disabled"
                                >
                                    {{ o.label }}
                                </option>
                            </select></label
                        ></template
                    > </template
                ><template v-else
                    ><label
                        >{{ $t('Package')
                        }}<select v-model="form.package">
                            <option
                                v-for="o in packages"
                                :key="o.value"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    ></template
                ></template
            >
            <template v-else-if="ui.step === 2">
                <template v-if="ui.lxc"
                    ><label
                        >{{ $t('LXC template')
                        }}<select v-model="form.lxc_template">
                            <option
                                v-for="o in ui.lxcTemplates"
                                :key="o.value"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    >
                    <p v-if="ui.templatesLoading">{{ $t('Loading…') }}</p>
                    <button
                        v-if="ui.templatesFailed"
                        type="button"
                        @click="ui.reloadTemplates++"
                    >
                        {{ $t('Retry') }}
                    </button></template
                >
                <template v-else
                    ><label
                        >{{ $t('Operating system')
                        }}<OsIcon :icon="ui.osIcon" /><select
                            v-model="form.os_template"
                        >
                            <option
                                v-for="o in ui.allowedOsTemplates"
                                :key="o.value"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    ><label
                        >{{ $t('App')
                        }}<select v-model="form.app">
                            <option
                                v-for="o in appsUi.selectOptions"
                                :key="o.value"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    >
                    <label
                        v-for="field in appsUi.selected?.inputs"
                        :key="field.key"
                        >{{ field.key }}
                        <select
                            v-if="field.type === 'enum'"
                            v-model="form.app_inputs[field.key]"
                        >
                            <option v-for="o in field.options" :key="o">
                                {{ o }}
                            </option>
                        </select>
                        <input
                            v-else-if="field.type === 'boolean'"
                            type="checkbox"
                            v-model="form.app_inputs[field.key]" />
                        <input
                            v-else
                            :type="
                                field.type === 'password' ? 'password' : 'text'
                            "
                            autocomplete="off"
                            :required="field.required"
                            v-model="
                                form.app_inputs[field.key]
                            " /></label></template
            ></template>
            <template v-else-if="ui.step === 3">
                <label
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
                ><label
                    >{{ $t('IPv4 pool')
                    }}<select v-model="form.ipv4_pool">
                        <option
                            v-for="o in ip.poolOptions"
                            :key="o.value"
                            :value="o.value"
                            :disabled="'disabled' in o && !!o.disabled"
                        >
                            {{ o.label }}
                        </option>
                    </select></label
                >
                <template v-if="ip.chosenPool"
                    ><label
                        >{{ $t('IP addresses') }}<input v-model="ip.search"
                    /></label>
                    <label v-for="addr in ip.shown" :key="addr"
                        ><input
                            type="checkbox"
                            v-model="form.ipv4_addresses"
                            :value="addr"
                            :disabled="
                                ip.full && !form.ipv4_addresses.includes(addr)
                            "
                        />{{ addr }}</label
                    ></template
                ></template
            >
            <template v-else-if="ui.step === 4">
                <label
                    >{{ $t('Hostname') }}<input v-model="form.hostname"
                /></label>
                <p>{{ ui.generatedHostname }}</p>
                <label
                    >{{ $t('Root password')
                    }}<input
                        v-model="form.root_password"
                        type="password"
                        autocomplete="new-password"
                /></label>
                <label
                    >{{ $t('SSH public keys')
                    }}<textarea v-model="form.ssh_keys" />
                </label>
                <p v-if="ui.testServer">
                    {{
                        $t(
                            'The chosen OS template is inactive, so this becomes a test server without a billing system. Activate the template to offer it to customers.',
                        )
                    }}
                </p>
                <template v-else-if="!ui.lxc"
                    ><label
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
                        }}<input
                            v-model="
                                form.external_client_id
                            " /></label></template
            ></template>
            <dl v-else>
                <div v-for="[label, value] in ui.summary" :key="label">
                    <dt>{{ label }}</dt>
                    <dd>{{ value }}</dd>
                </div>
            </dl>
            <p v-for="(message, key) in form.errors" :key="key" role="alert">
                {{ message }}
            </p>
            <p v-if="ui.missingForNext">{{ $t(ui.missingForNext) }}</p>
            <button
                type="button"
                v-if="ui.step > 0"
                @click="ui.go(ui.step - 1)"
            >
                {{ $t('Back') }}
            </button>
            <button
                :disabled="
                    form.processing ||
                    !ui.complete[ui.step] ||
                    (ui.step === ui.last && ui.missing)
                "
            >
                {{ $t(ui.step === ui.last ? 'Create server' : 'Next') }}
            </button>
            <Link :href="screenLinks.servers()">{{ $t('Cancel') }}</Link>
        </form>
    </section>
</template>
