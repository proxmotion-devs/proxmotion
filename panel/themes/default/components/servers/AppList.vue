<script setup lang="ts">
import {
    CircleArrowUp,
    CircleStop,
    Eye,
    PackagePlus,
    Play,
    RotateCcw,
    ScrollText,
    Trash2,
} from '@lucide/vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import AppInputFields from '@/components/servers/AppInputFields.vue';
import AppLogDialog from '@/components/servers/AppLogDialog.vue';
import AppOutputs from '@/components/servers/AppOutputs.vue';
import { Button } from '@/components/ui/button';
import { useServerApps, type ServerAppsProps } from '@proxmotion/theme-sdk';
const props = defineProps<ServerAppsProps>();

const {
    showOutputs,
    statusLabels,
    statusTone,
    runStatusLabels,
    runStatusTone,
    text,
    runBusy,
    busy,
    open,
    form,
    selected,
    appOptions,
    resetInputs,
    openDialog,
    submit,
    retryInstallation,
    actionOpen,
    running,
    actionForm,
    actionError,
    openAction,
    submitAction,
    uninstallOpen,
    removing,
    uninstallForm,
    openUninstall,
    submitUninstall,
    upgradeOpen,
    upgrading,
    upgradeForm,
    upgradeError,
    openUpgrade,
    submitUpgrade,
    cancelOpen,
    cancelling,
    cancelForm,
    openCancel,
    submitCancel,
    runLabel,
    logOpen,
    logHeading,
    logOptions,
    openAppLog,
    openRunLog,
    formatDateTime,
    formatPercent,
} = useServerApps(props);
</script>

<template>
    <div class="flex flex-col gap-3">
        <div>
            <Button
                variant="outline"
                :disabled="disabled || busy || options.length === 0"
                @click="openDialog"
            >
                <PackagePlus class="h-4 w-4" />
                {{ $t('Install app') }}
            </Button>
        </div>

        <details
            v-if="unavailable?.length"
            class="text-sm text-muted-foreground"
            data-test="unavailable-apps"
        >
            <summary class="cursor-pointer select-none">
                {{
                    $t('Not available on this server (:count)', {
                        count: String(unavailable.length),
                    })
                }}
            </summary>
            <ul class="mt-2 flex flex-col gap-1 pl-4">
                <li
                    v-for="app in unavailable"
                    :key="app.slug"
                    class="opacity-70"
                >
                    <span class="font-medium">{{ app.name }}</span
                    >:
                    {{ app.reason }}
                </li>
            </ul>
        </details>

        <div v-if="apps.length" class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-3 font-medium">{{ $t('App') }}</th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Status') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Progress') }}
                        </th>
                        <th class="px-4 py-3 font-medium">
                            {{ $t('Started') }}
                        </th>
                        <th class="px-4 py-3">
                            <span class="sr-only">{{ $t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="app in apps" :key="app.uuid">
                        <tr class="border-t align-top">
                            <td class="px-4 py-3">
                                <span class="font-medium">{{ app.app }}</span>
                                <span
                                    class="ml-1 text-xs text-muted-foreground"
                                    >{{ app.version }}</span
                                >
                                <StatusBadge
                                    v-if="app.is_trial"
                                    class="ml-1"
                                    tone="neutral"
                                    label="Trial"
                                />
                                <ul
                                    v-if="app.runs.length"
                                    class="mt-2 flex flex-col gap-1 text-xs text-muted-foreground"
                                    data-test="app-runs"
                                >
                                    <li
                                        v-for="run in app.runs"
                                        :key="run.uuid"
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span>{{ runLabel(run) }}</span>
                                        <StatusBadge
                                            :tone="runStatusTone[run.status]"
                                            :label="runStatusLabels[run.status]"
                                        />
                                        <span>{{
                                            formatDateTime(run.created_at)
                                        }}</span>
                                        <button
                                            v-if="run.status === 'running'"
                                            type="button"
                                            class="text-destructive underline underline-offset-2 hover:text-destructive/80"
                                            data-test="app-run-cancel"
                                            @click="openCancel(app, run)"
                                        >
                                            {{ $t('Cancel') }}
                                        </button>
                                        <button
                                            v-if="run.log"
                                            type="button"
                                            class="underline underline-offset-2 hover:text-foreground"
                                            data-test="app-run-log"
                                            @click="openRunLog(app, run)"
                                        >
                                            {{ $t('Log') }}
                                        </button>
                                        <span
                                            v-if="run.error"
                                            class="w-full break-words text-status-danger-text"
                                            >{{ run.error }}</span
                                        >
                                    </li>
                                </ul>
                            </td>
                            <td class="px-4 py-3">
                                <StatusBadge
                                    :tone="statusTone[app.status]"
                                    :label="statusLabels[app.status]"
                                />
                            </td>
                            <td class="px-4 py-3">
                                <span v-if="app.status === 'installing'"
                                    >{{ formatPercent(app.progress) }} · </span
                                >{{ app.step ?? '' }}
                                <p
                                    v-if="app.error"
                                    class="mt-1 text-xs break-words text-status-danger-text"
                                >
                                    {{ app.error }}
                                </p>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                {{ formatDateTime(app.created_at) }}
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <Button
                                        v-if="app.logs.length"
                                        variant="outline"
                                        size="sm"
                                        data-test="app-log"
                                        @click="openAppLog(app)"
                                    >
                                        <ScrollText class="h-4 w-4" />
                                        {{
                                            app.status === 'installing'
                                                ? $t('Watch')
                                                : $t('Log')
                                        }}
                                    </Button>
                                    <Button
                                        v-if="app.has_outputs"
                                        variant="outline"
                                        size="sm"
                                        data-test="app-show-outputs"
                                        @click="showOutputs(app)"
                                    >
                                        <Eye class="h-4 w-4" />
                                        {{ $t('Show details') }}
                                    </Button>
                                    <Button
                                        v-for="appAction in app.actions"
                                        :key="appAction.key"
                                        variant="outline"
                                        size="sm"
                                        :disabled="disabled || runBusy(app)"
                                        @click="openAction(app, appAction)"
                                    >
                                        <Play class="h-4 w-4" />
                                        {{
                                            text(appAction.label, appAction.key)
                                        }}
                                    </Button>
                                    <Button
                                        v-if="app.upgrade"
                                        variant="outline"
                                        size="sm"
                                        :disabled="disabled || busy"
                                        data-test="app-upgrade"
                                        @click="openUpgrade(app)"
                                    >
                                        <CircleArrowUp class="h-4 w-4" />
                                        {{
                                            $t('Upgrade to :version', {
                                                version: app.upgrade.version,
                                            })
                                        }}
                                    </Button>
                                    <Button
                                        v-if="app.status === 'installing'"
                                        variant="outline"
                                        size="sm"
                                        class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                        data-test="app-cancel"
                                        @click="openCancel(app)"
                                    >
                                        <CircleStop class="h-4 w-4" />
                                        {{ $t('Cancel') }}
                                    </Button>
                                    <Button
                                        v-if="app.status === 'failed'"
                                        variant="outline"
                                        size="sm"
                                        :disabled="disabled || busy"
                                        @click="retryInstallation(app)"
                                    >
                                        <RotateCcw class="h-4 w-4" />
                                        {{ $t('Retry') }}
                                    </Button>
                                    <Button
                                        v-if="app.can_uninstall"
                                        variant="outline"
                                        size="sm"
                                        class="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                        :disabled="disabled || busy"
                                        data-test="app-uninstall"
                                        @click="openUninstall(app)"
                                    >
                                        <Trash2 class="h-4 w-4" />
                                        {{ $t('Uninstall') }}
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr
                            v-if="
                                revealed && revealed.installation === app.uuid
                            "
                            class="bg-muted/30"
                        >
                            <td colspan="5" class="px-4 py-3">
                                <AppOutputs :revealed="revealed" />
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <p v-else class="text-sm text-muted-foreground">
            {{ $t('No apps installed.') }}
        </p>
    </div>

    <FormDialog
        v-model:open="open"
        title="Install app"
        description="The app is installed inside the server through the guest agent. This can take several minutes; the progress shows here."
        submit-label="Install"
        :processing="form.processing"
        @submit="submit"
    >
        <FormField label="App" for="app" :error="form.errors.app">
            <NativeSelect
                id="app"
                v-model="form.app"
                :options="appOptions"
                @change="resetInputs"
            />
        </FormField>

        <AppInputFields
            v-model="form.inputs"
            :inputs="selected?.inputs ?? []"
            :errors="form.errors as Record<string, string>"
            id-prefix="app_input"
        />
    </FormDialog>

    <FormDialog
        v-model:open="actionOpen"
        :title="running ? text(running.action.label, running.action.key) : ''"
        description="The action runs inside the server through the guest agent. Its outcome shows in the app's list; files it creates are handed to the billing system."
        submit-label="Run"
        :processing="actionForm.processing"
        @submit="submitAction"
    >
        <p v-if="actionError" class="text-sm text-status-danger-text">
            {{ actionError }}
        </p>
        <AppInputFields
            v-model="actionForm.inputs"
            :inputs="running?.action.inputs ?? []"
            :errors="actionForm.errors as Record<string, string>"
            id-prefix="app_action_input"
        />
    </FormDialog>

    <FormDialog
        v-model:open="upgradeOpen"
        title="Upgrade app"
        description="The new version's upgrade script runs inside the server and keeps the app's data and settings. If it fails, the app keeps its current version and the upgrade can be tried again."
        submit-label="Upgrade"
        :processing="upgradeForm.processing"
        @submit="submitUpgrade"
    >
        <p class="text-sm font-medium">
            {{ upgrading?.app }} {{ upgrading?.version }} →
            {{ upgrading?.upgrade?.version }}
        </p>
        <p v-if="upgradeError" class="text-sm text-status-danger-text">
            {{ upgradeError }}
        </p>
        <AppInputFields
            v-model="upgradeForm.inputs"
            :inputs="upgrading?.upgrade?.inputs ?? []"
            :errors="upgradeForm.errors as Record<string, string>"
            id-prefix="app_upgrade_input"
        />
    </FormDialog>

    <FormDialog
        v-model:open="uninstallOpen"
        title="Uninstall app"
        description="The app's uninstall script runs inside the server and removes the app and its data as the app describes. Its outputs (VPN profiles and the like) stop working. This cannot be undone."
        submit-label="Uninstall"
        :processing="uninstallForm.processing"
        @submit="submitUninstall"
    >
        <p class="text-sm font-medium">{{ removing?.app }}</p>
    </FormDialog>

    <FormDialog
        v-model:open="cancelOpen"
        :title="cancelling?.run ? 'Cancel script' : 'Cancel installation'"
        description="The script is stopped inside the server where it is, nothing it did is undone: the app may be left half installed. Retry or uninstall the app afterwards, or reinstall the server."
        submit-label="Stop script"
        :processing="cancelForm.processing"
        @submit="submitCancel"
    >
        <p class="text-sm font-medium">
            {{ cancelling?.app.app }}
            <template v-if="cancelling?.run">
                · {{ runLabel(cancelling.run) }}</template
            >
        </p>
    </FormDialog>

    <AppLogDialog
        v-model:open="logOpen"
        :heading="logHeading"
        :logs="logOptions"
    />
</template>
