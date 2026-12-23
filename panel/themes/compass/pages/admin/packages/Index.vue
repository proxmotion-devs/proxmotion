<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useLocale,
    screenLinks,
    NETWORK_MODELS,
    backupScheduleOptions,
    usePackageCatalog,
    type PackageCatalogProps,
} from '@proxmotion/theme-sdk';
import { ref } from 'vue';
const removing = ref(false);
function confirmRemoval(name: string, submit: (finish: () => void) => void) {
    if (removing.value || !window.confirm($tConfirm('Delete :name?', { name })))
        return;
    removing.value = true;
    submit(() => {
        removing.value = false;
    });
}
const { t: $tConfirm } = useLocale();
const props = defineProps<PackageCatalogProps>();
const {
    openForm,
    dialogOpen,
    editing,
    form,
    submit,
    remove,
    groupsByLocation,
    rulesetOptions,
} = usePackageCatalog(props);
</script>
<template>
    <Head :title="$t('Packages')" />
    <section class="grid gap-4">
        <h1>{{ $t('Packages') }}</h1>
        <button @click="openForm(null)">{{ $t('Add package') }}</button>
        <p v-if="!packages.length">{{ $t('No packages yet.') }}</p>
        <article v-for="pkg in packages" :key="pkg.uuid" class="flex gap-4">
            <strong>{{ pkg.name }}</strong
            ><span v-if="!pkg.is_active">{{ $t('Inactive') }}</span>
            <span>{{
                $t(':count vCPU', { count: String(pkg.cpu_cores) })
            }}</span>
            <button @click="openForm(pkg)">
                {{ $t('Edit :name', { name: pkg.name }) }}
            </button>
            <button
                :disabled="removing"
                @click="
                    confirmRemoval(pkg.name, (finish) =>
                        remove(pkg.uuid, finish),
                    )
                "
            >
                {{ $t('Delete') }}
            </button>
        </article>
        <form
            v-if="dialogOpen"
            class="grid gap-3 md:grid-cols-2"
            @submit.prevent="submit"
        >
            <h2>{{ $t(editing ? 'Edit package' : 'Add package') }}</h2>
            <label
                >{{ $t('Name') }}<input required v-model="form.name"
            /></label>
            <label
                >{{ $t('vCPU cores')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.cpu_cores"
            /></label>
            <label
                >{{ $t('Memory (MiB)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.memory_mib"
            /></label>
            <label
                >{{ $t('Disk (GiB)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.disk_gib"
            /></label>
            <label
                >{{ $t('Monthly traffic (GB)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.traffic_gb"
            /></label>
            <label
                >{{ $t('Port speed (Mbps)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.port_speed_mbps"
            /></label>
            <label
                >{{ $t('Port speed over the quota (Mbps)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.over_quota_speed_mbps"
            /></label>
            <label
                >{{ $t('CPU limit (cores)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.cpu_limit"
            /></label>
            <label
                >{{ $t('CPU weight')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.cpu_units"
            /></label>
            <label
                >{{ $t('Disk speed (MB/s)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.disk_mb_s"
            /></label>
            <label
                >{{ $t('Disk operations (IOPS)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.disk_iops"
            /></label>
            <label
                >{{ $t('Reinstalls')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.reinstall_limit"
            /></label>
            <label
                >{{ $t('Within (days)')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.reinstall_period_days"
            /></label>
            <label
                >{{ $t('IPv4 addresses')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.ipv4_count"
            /></label>
            <label
                >{{ $t('IPv6 addresses')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.ipv6_count"
            /></label>
            <label
                >{{ $t('Snapshots')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.snapshot_slots"
            /></label>
            <label
                >{{ $t('Backups')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.backup_slots"
            /></label>
            <label
                >{{ $t('Sort order')
                }}<input
                    type="number"
                    step="any"
                    v-model.number="form.sort_order"
            /></label>
            <label
                >{{ $t('Scheduled backups')
                }}<select v-model="form.backup_schedule">
                    <option
                        v-for="o in backupScheduleOptions()"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <label
                >{{ $t('Firewall rule set')
                }}<select v-model="form.firewall_ruleset">
                    <option
                        v-for="o in rulesetOptions"
                        :key="o.value"
                        :value="o.value"
                    >
                        {{ o.label }}
                    </option>
                </select></label
            >
            <fieldset>
                <legend>{{ $t('Network models') }}</legend>
                <label v-for="m in NETWORK_MODELS" :key="m.value"
                    ><input
                        type="checkbox"
                        v-model="form.network_models"
                        :value="m.value"
                    />{{ $t(m.label) }}</label
                >
            </fieldset>
            <fieldset>
                <legend>{{ $t('Placement groups') }}</legend>
                <div
                    v-for="[location, groups] in groupsByLocation"
                    :key="location"
                >
                    {{ location
                    }}<label v-for="g in groups" :key="g.id"
                        ><input
                            type="checkbox"
                            v-model="form.placement_group_ids"
                            :value="g.id"
                        />{{ g.name }}</label
                    >
                </div>
                <Link
                    v-if="!groupsByLocation.length"
                    :href="screenLinks.placementGroups()"
                    >{{ $t('Create one under Placement groups') }}</Link
                >
            </fieldset>
            <fieldset>
                <legend>{{ $t('OS templates') }}</legend>
                <label v-for="item in osTemplates" :key="item.id"
                    ><input
                        type="checkbox"
                        v-model="form.os_template_ids"
                        :value="item.id"
                    />{{ item.name }}
                    {{ item.active ? '' : $t('inactive') }}</label
                >
            </fieldset>
            <label
                ><input type="checkbox" v-model="form.is_active" />{{
                    $t('Active (can be sold)')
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
    </section>
</template>
