<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight, RefreshCw } from '@lucide/vue';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import AdminTabs from '@/components/admin/AdminTabs.vue';
import FormField from '@/components/admin/FormField.vue';
import ManagedUpgrade from '@/components/admin/ManagedUpgrade.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Notice from '@/components/admin/Notice.vue';
import UpdateHistory from '@/components/admin/UpdateHistory.vue';
import UpdateNotes from '@/components/admin/UpdateNotes.vue';
import UpdateSecurity from '@/components/admin/UpdateSecurity.vue';
import UpgradeCommands from '@/components/admin/UpgradeCommands.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useUpdates,
    type UpdatesProps as Props,
} from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Updates', href: screenLinks.updates() }],
    },
});

const props = defineProps<Props>();
const {
    upgrading,
    updateState,
    blockers,
    setupSteps,
    tab,
    securityCount,
    findings,
    hostSoftware,
    vulnerabilityStatus,
    reviewFix,
    hostUpgradeStatus,
    installHint,
    installForm,
    startUpgrade,
    releaseNotes,
    selected,
    docker,
    result,
    labels,
    commands,
    form,
    date,
    refresh,
    securityForm,
    refreshSecurity,
    reloadSecurity,
    newer,
    target,
    choose,
    preflightTones,
    upgradeTones,
    upgradeLabels,
} = useUpdates(props);

const channels = Object.keys(labels) as (keyof typeof labels)[];
const tabs = computed(() => [
    { value: 'notes', label: "What's new" },
    { value: 'security', label: 'Security', count: securityCount.value },
    { value: 'history', label: 'History' },
]);

function selectTab(value: string) {
    if (value === 'notes' || value === 'security' || value === 'history')
        tab.value = value;
}
</script>

<template>
    <Head title="Updates" />
    <main class="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-6 p-4">
        <Heading title="Updates" />
        <section
            id="upgrade-review"
            class="min-w-0 scroll-mt-20 space-y-4 rounded-xl border p-4 text-sm"
            :aria-label="$t('Panel update')"
            tabindex="-1"
        >
            <div class="flex flex-wrap items-end gap-3" aria-live="polite">
                <div>
                    <p class="text-muted-foreground">
                        {{ $t('Installed version') }}
                    </p>
                    <p class="font-mono text-lg tabular-nums">
                        {{ current }}
                    </p>
                </div>
                <template v-if="target">
                    <ArrowRight
                        class="mb-1 size-5 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <div>
                        <p class="text-muted-foreground">
                            {{ $t('Target version') }}
                        </p>
                        <p class="font-mono text-lg font-semibold tabular-nums">
                            {{ target }}
                        </p>
                    </div>
                </template>
                <p v-else-if="!upgrading" class="text-base font-medium">
                    {{
                        checked
                            ? $t('Proxmotion is up to date')
                            : $t('Not checked for updates yet')
                    }}
                </p>
            </div>
            <ManagedUpgrade
                :state="updateState"
                :upgrading="upgrading"
                :target="target"
                :form="installForm"
                :hint="installHint"
                :setup-steps="setupSteps"
                :blockers="blockers"
                :can-backup="can?.backup"
                :operation="hostUpgrade"
                :status="hostUpgradeStatus"
                @start="startUpgrade"
            />
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="text-muted-foreground">
                    {{ $t('Last successful check') }} ·
                    <span class="tabular-nums">
                        {{ checked ? date(checked) : $t('Never') }}
                    </span>
                    ·
                    {{ $t(automatic ? 'Checks daily' : 'Manual checks only') }}
                </div>
                <Button
                    variant="outline"
                    :disabled="form.processing"
                    @click="refresh"
                >
                    <Spinner v-if="form.processing" />
                    <RefreshCw v-else aria-hidden="true" />
                    {{
                        $t(
                            form.processing
                                ? 'Checking for updates…'
                                : 'Check for updates',
                        )
                    }}
                </Button>
            </div>
            <div class="border-t pt-2">
                <details>
                    <summary class="cursor-pointer py-2 font-medium">
                        {{ $t('Other versions and channels') }}
                    </summary>
                    <div class="space-y-3 py-2">
                        <div class="grid max-w-xl gap-3 sm:grid-cols-2">
                            <FormField
                                label="Release channel preview"
                                for="update-channel"
                            >
                                <NativeSelect
                                    id="update-channel"
                                    :model-value="selected"
                                    :options="
                                        channels.map((value) => ({
                                            value,
                                            label: $t(labels[value]),
                                        }))
                                    "
                                    @update:model-value="
                                        selected = $event ?? selected
                                    "
                                />
                            </FormField>
                            <FormField
                                v-if="newer.length > 1"
                                label="Target version"
                                for="update-target"
                            >
                                <NativeSelect
                                    id="update-target"
                                    :model-value="target"
                                    :options="
                                        newer.map((version) => ({
                                            value: version,
                                            label: version,
                                        }))
                                    "
                                    data-test="update-target"
                                    @update:model-value="choose"
                                />
                            </FormField>
                        </div>
                        <p class="text-muted-foreground">
                            {{ $t('Host channel') }} ·
                            {{ channel ? $t(labels[channel]) : '—' }}
                            ({{ $t(configured ? 'Configured' : 'Inferred') }}).
                            {{
                                $t(
                                    'Previewing a channel leaves the host preference unchanged.',
                                )
                            }}
                        </p>
                    </div>
                </details>
                <details>
                    <summary class="cursor-pointer py-2 font-medium">
                        {{ $t('Update from the command line') }}
                    </summary>
                    <div class="space-y-3 py-2">
                        <div class="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                :variant="docker ? 'outline' : 'secondary'"
                                :aria-pressed="!docker"
                                @click="docker = false"
                            >
                                {{ $t('Native') }}
                            </Button>
                            <Button
                                size="sm"
                                :variant="docker ? 'secondary' : 'outline'"
                                :aria-pressed="docker"
                                @click="docker = true"
                            >
                                {{ $t('Docker Compose') }}
                            </Button>
                        </div>
                        <p class="text-muted-foreground">
                            {{
                                $t(
                                    docker
                                        ? 'Run the updated installer from your Compose project directory.'
                                        : 'Run these commands on the panel host.',
                                )
                            }}
                        </p>
                        <UpgradeCommands :lines="commands" />
                        <p class="text-xs text-muted-foreground">
                            {{
                                $t(
                                    'Verify the target and back up your panel before upgrading. The host resolves the latest eligible version at run time.',
                                )
                            }}
                        </p>
                    </div>
                </details>
            </div>
        </section>

        <Notice v-if="failed" role="alert" tone="danger">
            {{ date(failed) }} ·
            {{ $t('Check failed. Previous results may be out of date.') }}
        </Notice>
        <Notice v-if="!channel" role="alert">
            {{
                $t(
                    'Unknown host channel. Check the panel version and PROXMOTION_CHANNEL.',
                )
            }}
        </Notice>

        <div class="min-w-0 border-b">
            <AdminTabs
                label="Updates"
                id-prefix="updates"
                panel-id="updates-panel"
                :tabs="tabs"
                :model-value="tab"
                @select="selectTab"
            />
        </div>
        <div
            id="updates-panel"
            role="tabpanel"
            :aria-labelledby="`updates-${tab}`"
            tabindex="0"
            class="min-w-0 space-y-4"
        >
            <UpdateNotes
                v-if="tab === 'notes'"
                :checked="checked"
                :result="result"
                :selected="selected"
                :labels="labels"
                :release-notes="releaseNotes"
                :preflight="preflight"
                :preflight-tones="preflightTones"
                :can="can"
            />
            <template v-else-if="tab === 'security'"
                ><div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="vulnerabilities?.enabled"
                        class="me-auto text-sm text-muted-foreground"
                        >{{ $t('Security checks run every 15 minutes.') }}</span
                    >
                    <button
                        v-if="vulnerabilities?.enabled"
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        :disabled="securityForm.processing"
                        @click="refreshSecurity"
                    >
                        {{ $t('Check security now') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        @click="reloadSecurity"
                    >
                        {{ $t('Refresh results') }}
                    </button>
                    <Link
                        v-if="can?.monitoring"
                        :href="can.monitoring"
                        class="rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50"
                        >{{ $t('Monitoring settings') }}</Link
                    >
                </div>
                <UpdateSecurity
                    :vulnerabilities="vulnerabilities"
                    :findings="findings"
                    :vulnerability-status="vulnerabilityStatus"
                    :host-software="hostSoftware"
                    @review="reviewFix"
                /> </template
            ><UpdateHistory
                v-else
                :upgrades="upgrades"
                :history="history"
                :operation="upgrading ? null : hostUpgrade"
                :status="hostUpgradeStatus"
                :upgrade-tones="upgradeTones"
                :upgrade-labels="upgradeLabels"
            />
        </div>
    </main>
</template>
