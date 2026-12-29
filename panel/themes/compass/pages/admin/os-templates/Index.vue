<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { reactive } from 'vue';
import OsIcon from '../../../components/OsIcon.vue';
import OsIconPicker from '../../../components/OsIconPicker.vue';
import {
    useOsTemplates,
    type OsTemplatesProps,
    useLocale,
    catalogLinks,
    useOperatingSystems,
    useOsReleaseCheck,
    useContainerTemplates,
} from '@proxmotion/theme-sdk';
const props = defineProps<OsTemplatesProps>();
const ui = reactive(useOsTemplates(props));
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
import { computed } from 'vue';
const systemsUi = reactive(useOperatingSystems());
const lxc = reactive(
    useContainerTemplates({
        get systems() {
            return props.systems;
        },
        get archives() {
            return props.containerArchives;
        },
        get templates() {
            return props.containerTemplates;
        },
    }),
);
const check = reactive(
    useOsReleaseCheck(
        {
            get template() {
                return ui.checking!;
            },
        },
        computed(() => ui.checkOpen),
    ),
);
</script>
<template>
    <Head :title="$t('OS templates')" />
    <section class="grid gap-4">
        <h1>{{ $t('OS templates') }}</h1>
        <nav class="flex gap-4">
            <Link
                v-for="(label, key) in {
                    vm: 'VM templates',
                    lxc: 'LXC templates',
                    systems: 'Operating systems',
                }"
                :key="key"
                :href="catalogLinks.templates(key)"
                >{{ $t(label) }}</Link
            >
        </nav>
        <template v-if="section === 'vm'">
            <button type="button" @click="ui.openForm(null)">
                {{ $t('Add VM template') }}
            </button>
            <button
                v-for="item in found"
                :key="item.name"
                @click="ui.openForm(null, item)"
            >
                {{ item.name }} · {{ item.places.join(', ') }}
            </button>
            <article
                v-for="t in templates"
                :key="t.uuid"
                class="flex flex-wrap gap-3"
            >
                <OsIcon :icon="t.icon" /><strong>{{ t.name }}</strong
                >{{ ui.systemOf(t) }}
                {{ ui.mappedLabel(t) }}
                <Link :href="catalogLinks.scripts(t.uuid)">{{
                    $t('Scripts')
                }}</Link>
                <button
                    type="button"
                    v-if="t.platform === 'linux'"
                    @click="ui.checking = t"
                >
                    {{ $t('Check against a server') }}</button
                ><button type="button" @click="ui.openForm(t)">
                    {{ $t('Edit') }}</button
                ><button
                    type="button"
                    @click="
                        confirmRemoval(t.name, (finish) =>
                            ui.remove(t.uuid, finish),
                        )
                    "
                >
                    {{ $t('Delete') }}
                </button>
            </article>
            <aside v-if="ui.checking">
                <h2>{{ ui.checking.name }}</h2>
                <button
                    v-for="s in check.servers"
                    :key="s.value"
                    @click="check.pick(s.value)"
                >
                    {{ s.label }}
                </button>
                <p v-if="check.loading">{{ $t('Loading…') }}</p>
                <p v-if="check.error" role="alert">{{ check.error }}</p>
                <p>{{ check.reported }}</p>
                <Link
                    v-if="check.noServer"
                    :href="catalogLinks.createServer(ui.checking.uuid)"
                    >{{ $t('Create server') }}</Link
                >
                <button type="button" @click="ui.checkOpen = false">
                    {{ $t('Close') }}
                </button>
            </aside>
            <template v-if="ui.dialogOpen"
                ><form
                    class="grid gap-3 border p-4"
                    @submit.prevent="ui.submit"
                >
                    <label v-for="p in ui.platformOptions" :key="p.value"
                        ><input
                            type="radio"
                            :checked="ui.platform === p.value"
                            @change="ui.changePlatform(p.value)"
                        />{{ p.label }}</label
                    >
                    <label
                        >{{ $t('Operating system version')
                        }}<select v-model="ui.form.operating_system_version_id">
                            <option
                                v-for="o in ui.osOptions"
                                :key="String(o.value)"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    ><label
                        >{{ $t('Name')
                        }}<input type="text" v-model="ui.form.name"
                    /></label>
                    <label
                        >{{ $t('Clone method')
                        }}<select v-model="ui.form.clone_mode">
                            <option
                                v-for="o in ui.cloneModeOptions"
                                :key="String(o.value)"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    ><label
                        >{{ $t('Sort order')
                        }}<input
                            type="number"
                            v-model="ui.form.sort_order" /></label
                    ><label
                        >{{ $t('Active (offered to customers)')
                        }}<input type="checkbox" v-model="ui.form.is_active"
                    /></label>
                    <fieldset v-for="g in ui.templatesByName" :key="g.name">
                        <legend>{{ g.name }}</legend>
                        <label v-for="t in g.templates" :key="t.id"
                            ><input
                                type="checkbox"
                                v-model="ui.form.proxmox_template_ids"
                                :value="t.id"
                            />{{ t.cluster }} #{{ t.vmid }}</label
                        >
                    </fieldset>
                    <OsIconPicker
                        :form="ui.form"
                        :presets="iconPresets"
                        :current="ui.editing"
                        :inherited="ui.inheritedIcon"
                    />
                    <p
                        role="alert"
                        v-for="(message, key) in ui.form.errors"
                        :key="key"
                    >
                        {{ message }}
                    </p>
                    <button :disabled="ui.form.processing || !ui.canSubmit">
                        {{ $t('Save') }}</button
                    ><button type="button" @click="ui.dialogOpen = false">
                        {{ $t('Cancel') }}
                    </button>
                </form></template
            ></template
        >
        <template v-else-if="section === 'lxc'">
            <button type="button" @click="lxc.openForm()">
                {{ $t('Add LXC template') }}
            </button>
            <article v-for="t in containerTemplates" :key="t.uuid">
                {{ t.name
                }}<button type="button" @click="lxc.openForm(t)">
                    {{ $t('Edit') }}</button
                ><button
                    type="button"
                    @click="
                        confirmRemoval(t.name, (finish) =>
                            lxc.remove(t.uuid, finish),
                        )
                    "
                >
                    {{ $t('Delete') }}
                </button>
            </article>
            <template v-if="lxc.open"
                ><form class="grid gap-3 border p-4" @submit.prevent="lxc.save">
                    <label
                        >{{ $t('Name')
                        }}<input type="text" v-model="lxc.form.name" /></label
                    ><label
                        >{{ $t('Operating system version')
                        }}<select
                            v-model="lxc.form.operating_system_version_id"
                        >
                            <option
                                v-for="o in lxc.versions"
                                :key="String(o.value)"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    ><label
                        >{{ $t('Active (offered to customers)')
                        }}<input
                            type="checkbox"
                            v-model="lxc.form.is_active" /></label
                    ><label v-for="a in lxc.archiveOptions" :key="a.id"
                        ><input
                            type="checkbox"
                            v-model="lxc.form.archive_ids"
                            :value="a.id"
                        />{{ lxc.filename(a) }} {{ lxc.place(a) }}
                        {{ $t(lxc.status[a.status].label) }}</label
                    >
                    <p
                        role="alert"
                        v-for="(message, key) in lxc.form.errors"
                        :key="key"
                    >
                        {{ message }}
                    </p>
                    <button :disabled="lxc.form.processing || !lxc.canSubmit">
                        {{ $t('Save') }}</button
                    ><button type="button" @click="lxc.open = false">
                        {{ $t('Cancel') }}
                    </button>
                </form></template
            ></template
        >
        <template v-else>
            <button type="button" @click="systemsUi.openSystem(null)">
                {{ $t('Add operating system') }}
            </button>
            <article v-for="s in systems" :key="s.id" class="grid gap-2">
                <h2 class="flex items-center gap-2">
                    <OsIcon :icon="s.icon" />{{ s.name }}
                </h2>
                <button type="button" @click="systemsUi.openSystem(s)">
                    {{ $t('Edit') }}</button
                ><button type="button" @click="systemsUi.openVersion(s)">
                    {{ $t('Version') }}
                </button>
                <button
                    :disabled="systemsUi.inUse(s)"
                    @click="
                        confirmRemoval(s.name, (finish) =>
                            systemsUi.remove(s.id, finish),
                        )
                    "
                >
                    {{ $t('Delete') }}
                </button>
                <p v-if="s.apps">
                    {{
                        $t(systemsUi.systemDeleteDescription(s)!, {
                            count: String(s.apps),
                        })
                    }}
                </p>
                <div v-for="v in s.versions" :key="v.id">
                    {{ v.version
                    }}<button
                        :disabled="v.templates > 0"
                        @click="systemsUi.askRemoveVersion(s, v)"
                    >
                        {{ $t('Delete version') }}
                    </button>
                </div>
            </article>
            <div v-if="systemsUi.removingOpen">
                {{ systemsUi.removeDescription
                }}<button type="button" @click="systemsUi.removeVersion">
                    {{ $t('Delete version') }}</button
                ><button type="button" @click="systemsUi.removingOpen = false">
                    {{ $t('Cancel') }}
                </button>
            </div>
            <template v-if="systemsUi.systemOpen"
                ><form
                    class="grid gap-3 border p-4"
                    @submit.prevent="systemsUi.saveSystem"
                >
                    <label
                        >{{ $t('Name')
                        }}<input
                            type="text"
                            v-model="systemsUi.system.name" /></label
                    ><label
                        >{{ $t('Kernel family')
                        }}<select v-model="systemsUi.system.kernel_family">
                            <option
                                v-for="o in systemsUi.familyOptions"
                                :key="String(o.value)"
                                :value="o.value"
                                :disabled="'disabled' in o && !!o.disabled"
                            >
                                {{ o.label }}
                            </option>
                        </select></label
                    >
                    <OsIconPicker
                        :form="systemsUi.system"
                        :presets="iconPresets"
                        :current="systemsUi.editing"
                        :inherited="systemsUi.inheritedIcon"
                    />
                    <p
                        role="alert"
                        v-for="(message, key) in systemsUi.system.errors"
                        :key="key"
                    >
                        {{ message }}
                    </p>
                    <button :disabled="systemsUi.system.processing || false">
                        {{ $t('Save') }}</button
                    ><button
                        type="button"
                        @click="systemsUi.systemOpen = false"
                    >
                        {{ $t('Cancel') }}
                    </button>
                </form></template
            >
            <template v-if="systemsUi.versionOpen"
                ><form
                    class="grid gap-3 border p-4"
                    @submit.prevent="systemsUi.saveVersion"
                >
                    <label
                        >{{ $t('Version')
                        }}<input
                            type="text"
                            v-model="systemsUi.version.version"
                    /></label>
                    <p
                        role="alert"
                        v-for="(message, key) in systemsUi.version.errors"
                        :key="key"
                    >
                        {{ message }}
                    </p>
                    <button :disabled="systemsUi.version.processing || false">
                        {{ $t('Save') }}</button
                    ><button
                        type="button"
                        @click="systemsUi.versionOpen = false"
                    >
                        {{ $t('Cancel') }}
                    </button>
                </form></template
            >
        </template>
    </section>
</template>
