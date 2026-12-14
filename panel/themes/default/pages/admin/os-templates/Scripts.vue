<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Play, Plus, RotateCcw, Save, Trash2, Upload } from '@lucide/vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import CustomScriptCard from '@/components/admin/CustomScriptCard.vue';
import DraftRunDialog from '@/components/admin/DraftRunDialog.vue';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import GuestScriptRuns from '@/components/admin/GuestScriptRuns.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import CodeEditor from '@/components/apps/CodeEditor.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { destroy, discard, publish } from '@/routes/admin/os-templates/scripts';
import { kernelFamilyLabels } from '@/lib/osTemplates';
import type { Props } from '@/screens/admin/os-templates/Scripts';
import { useScripts } from '@/screens/admin/os-templates/Scripts';

const props = defineProps<Props>();
const {
    defaultScriptLabels,
    eventTitles,
    eventDescriptions,
    stageGroups,
    timeLimit,
    forms,
    tryOn,
    trace,
    save,
    visit,
    draftRun,
    draftRunOpen,
    tryScript,
    asking,
    askingOpen,
    askPublish,
    askDiscard,
    follow,
    bytes,
    customAt,
    events,
    settingsOpen,
    editing,
    settings,
    openSettings,
    toggleEvent,
    saveSettings,
} = useScripts(props);
</script>

<template>
    <Head title="Scripts" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            :title="template.name"
            description="Scripts run through the guest agent as root on Linux and FreeBSD, or SYSTEM on Windows. Inputs are written to separate files."
        />
        <p class="-mt-4 text-sm text-muted-foreground">
            {{ $t('Kernel family') }}
            <span class="font-medium">{{
                kernelFamilyLabels[template.kernel_family]
            }}</span>
        </p>

        <section class="grid gap-4 rounded-xl border p-4">
            <div class="grid gap-1">
                <h2 class="font-medium">{{ $t('When the scripts run') }}</h2>
                <p class="max-w-3xl text-sm text-muted-foreground">
                    {{
                        $t(
                            'The template is cloned, not installed: nothing runs before the first boot. Settings every server needs from its first boot belong in the template itself.',
                        )
                    }}
                </p>
            </div>
            <div class="grid gap-6 lg:grid-cols-2">
                <div
                    v-for="group in stageGroups"
                    :key="group.title"
                    class="grid content-start gap-2"
                >
                    <h3 class="text-sm font-medium">
                        {{ $t(group.title) }}
                    </h3>
                    <ol class="grid gap-2">
                        <li
                            v-for="(stage, index) in group.stages"
                            :key="stage.title"
                            class="flex gap-3 text-sm"
                        >
                            <span
                                class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border text-xs"
                                :class="
                                    stage.event
                                        ? 'border-foreground bg-foreground text-background'
                                        : 'text-muted-foreground'
                                "
                                aria-hidden="true"
                                >{{ group.numbered ? index + 1 : '•' }}</span
                            >
                            <span class="grid gap-0.5">
                                <a
                                    v-if="stage.event"
                                    :href="`#script-${stage.event}`"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ $t(stage.title) }}</a
                                >
                                <span v-else class="font-medium">{{
                                    $t(stage.title)
                                }}</span>
                                <span class="text-muted-foreground">{{
                                    $t(stage.detail)
                                }}</span>
                                <span
                                    v-if="
                                        stage.event &&
                                        customAt(stage.event).length
                                    "
                                    class="text-xs"
                                    >{{
                                        $t('Then: :scripts', {
                                            scripts: customAt(stage.event).join(
                                                ', ',
                                            ),
                                        })
                                    }}</span
                                >
                            </span>
                        </li>
                    </ol>
                </div>
            </div>
        </section>

        <section
            v-for="slot in scripts"
            :id="`script-${slot.event}`"
            :key="slot.event"
            class="flex scroll-mt-4 flex-col gap-3 rounded-xl border p-4"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="grid gap-1">
                    <h2 class="flex items-center gap-2 font-medium">
                        {{ $t(eventTitles[slot.event]) }}
                        <StatusBadge
                            v-if="slot.content !== null"
                            tone="neutral"
                            label="Published template script"
                        />
                        <StatusBadge
                            v-else-if="slot.default_family !== null"
                            tone="neutral"
                            :label="defaultScriptLabels[slot.default_family]"
                        />
                        <StatusBadge v-else tone="neutral" label="None" />
                        <StatusBadge
                            v-if="slot.draft !== null"
                            tone="neutral"
                            label="Draft"
                        />
                    </h2>
                    <p class="max-w-3xl text-sm text-muted-foreground">
                        {{ $t(eventDescriptions[slot.event]) }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ $t('Inputs') }}:
                        <code class="font-mono">{{
                            slot.inputs.join(', ')
                        }}</code>
                        · {{ $t('Time limit') }}:
                        {{ timeLimit(slot.timeout_seconds) }}
                    </p>
                    <p
                        v-if="slot.event === 'provisioned'"
                        class="max-w-3xl text-sm text-muted-foreground"
                    >
                        {{
                            template.platform === 'windows'
                                ? $t(
                                      'The task waits for the script. Start longer work (large installs, updates) in the background, for example as a scheduled task, and let the script return.',
                                  )
                                : $t(
                                      'The task waits for the script. Start longer work (large installs, updates) in the background, for example with systemd-run --collect, and let the script return.',
                                  )
                        }}
                    </p>
                </div>
            </div>

            <CodeEditor
                v-model="forms[slot.event].script"
                :language="
                    template.platform === 'windows' ? 'powershell' : 'shell'
                "
                :aria-label="$t(eventTitles[slot.event])"
                :placeholder="
                    template.platform === 'windows'
                        ? '# PowerShell'
                        : '#!/bin/sh'
                "
            />
            <p
                v-if="forms[slot.event].errors.script"
                class="text-sm text-status-danger-text"
            >
                {{ forms[slot.event].errors.script }}
            </p>

            <p
                v-if="slot.draft !== null"
                class="text-sm text-status-warning-text"
            >
                {{
                    $t(
                        'You are editing a draft. Operations keep running the published script until you publish the draft; trial runs use the draft.',
                    )
                }}
            </p>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    :disabled="
                        forms[slot.event].processing ||
                        !forms[slot.event].isDirty
                    "
                    @click="save(slot.event)"
                >
                    <Save class="h-4 w-4" />
                    {{ $t('Save draft') }}
                </Button>
                <Button
                    v-if="slot.draft !== null"
                    variant="outline"
                    :disabled="forms[slot.event].isDirty"
                    :title="
                        forms[slot.event].isDirty
                            ? $t('Save the script first.')
                            : undefined
                    "
                    @click="
                        askPublish(() =>
                            visit(
                                publish([template.uuid, slot.event]),
                                slot.event,
                            ),
                        )
                    "
                >
                    <Upload class="h-4 w-4" />
                    {{ $t('Publish') }}
                </Button>
                <Button
                    v-if="slot.draft !== null"
                    variant="outline"
                    @click="
                        askDiscard(() =>
                            visit(
                                discard([template.uuid, slot.event]),
                                slot.event,
                            ),
                        )
                    "
                >
                    <Trash2 class="h-4 w-4" />
                    {{ $t('Discard draft') }}
                </Button>
                <Button
                    v-if="slot.content !== null"
                    variant="outline"
                    @click="
                        asking = {
                            title: 'Reset to the default script?',
                            description: $t(
                                'The published script is removed and servers run the default script again. A draft stays.',
                            ),
                            confirmLabel: 'Reset to default',
                            destructive: true,
                            go: () =>
                                visit(
                                    destroy([template.uuid, slot.event]),
                                    slot.event,
                                ),
                        }
                    "
                >
                    <RotateCcw class="h-4 w-4" />
                    {{ $t('Reset to default') }}
                </Button>
                <span class="text-xs text-muted-foreground">
                    {{
                        $t(':used of :max bytes', {
                            used: String(bytes(forms[slot.event].script)),
                            max: String(maxBytes),
                        })
                    }}
                </span>

                <div
                    v-if="
                        slot.can_be_tried &&
                        (slot.content !== null ||
                            slot.draft !== null ||
                            slot.default !== null)
                    "
                    class="ml-auto flex flex-wrap items-center gap-2"
                >
                    <template v-if="servers.length">
                        <label
                            v-if="canTrace"
                            class="flex items-center gap-2 text-sm"
                            :title="
                                $t(
                                    'Runs the script with sh -x: every command is printed to the error output before it runs.',
                                )
                            "
                        >
                            <Checkbox v-model="trace[slot.event]" />
                            {{ $t('Trace commands') }}
                        </label>
                        <NativeSelect
                            v-model="tryOn[slot.event]"
                            :options="servers"
                            :aria-label="$t('Server')"
                            class="w-56"
                        />
                        <Button
                            variant="outline"
                            :disabled="
                                !tryOn[slot.event] || forms[slot.event].isDirty
                            "
                            :title="
                                forms[slot.event].isDirty
                                    ? $t('Save the script first.')
                                    : undefined
                            "
                            @click="tryScript(slot)"
                        >
                            <Play class="h-4 w-4" />
                            {{
                                slot.draft !== null
                                    ? $t('Run draft on server')
                                    : $t('Run on server')
                            }}
                        </Button>
                    </template>
                    <span v-else class="text-xs text-muted-foreground">{{
                        $t('No active server uses this template.')
                    }}</span>
                </div>
            </div>

            <GuestScriptRuns :runs="logs[slot.event] ?? []" />
        </section>

        <section id="custom-scripts" class="flex scroll-mt-4 flex-col gap-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="grid gap-1">
                    <h2 class="font-medium">{{ $t('Custom scripts') }}</h2>
                    <p class="max-w-3xl text-sm text-muted-foreground">
                        {{
                            $t(
                                "Your own scripts. Run them by hand from the server page, or after the script of the events you tick, in this order; a failing one only leaves a note. Inputs: server, hostname, mac, trigger (the event, manual or trial), addresses, and at an event that event's inputs (never a password).",
                            )
                        }}
                    </p>
                </div>
                <Button @click="openSettings(null)">
                    <Plus class="h-4 w-4" />
                    {{ $t('Add script') }}
                </Button>
            </div>

            <p
                v-if="!customScripts.length"
                class="rounded-xl border border-dashed p-4 text-sm text-muted-foreground"
            >
                {{ $t('No custom scripts yet.') }}
            </p>
            <CustomScriptCard
                v-for="(script, position) in customScripts"
                :key="script.uuid"
                :template="template"
                :script="script"
                :runs="customLogs[script.uuid] ?? []"
                :servers="servers"
                :event-titles="eventTitles"
                :can-trace="canTrace"
                :max-bytes="maxBytes"
                :first="position === 0"
                :last="position === customScripts.length - 1"
                @edit="openSettings"
                @started="(after) => follow(script.uuid, after)"
            />
        </section>

        <FormDialog
            v-model:open="settingsOpen"
            :title="editing ? 'Edit script' : 'Add script'"
            :description="
                editing
                    ? 'Name and triggers apply at once, also to the published script.'
                    : 'The script starts as a draft: try it on a server, then publish it.'
            "
            :processing="settings.processing"
            @submit="saveSettings"
        >
            <FormField
                label="Name"
                for="script-name"
                :error="settings.errors.name"
            >
                <Input
                    id="script-name"
                    v-model="settings.name"
                    required
                    maxlength="64"
                    :placeholder="$t('Monitoring agent')"
                />
            </FormField>
            <fieldset class="grid gap-2">
                <legend class="mb-1 text-sm font-medium">
                    {{ $t('Triggers') }}
                </legend>
                <label class="flex items-start gap-2 text-sm">
                    <Checkbox v-model="settings.manual" class="mt-0.5" />
                    <span class="grid gap-0.5">
                        <span>{{ $t('Run by hand') }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            $t('Listed under Run script on the server page.')
                        }}</span>
                    </span>
                </label>
                <label
                    v-for="event in events"
                    :key="event"
                    class="flex items-start gap-2 text-sm"
                >
                    <Checkbox
                        :model-value="settings.events.includes(event)"
                        class="mt-0.5"
                        @update:model-value="
                            toggleEvent(event, $event === true)
                        "
                    />
                    <span>{{
                        $t('After: :event', { event: $t(eventTitles[event]) })
                    }}</span>
                </label>
                <p
                    v-if="settings.errors.events"
                    class="text-sm text-status-danger-text"
                >
                    {{ settings.errors.events }}
                </p>
            </fieldset>
        </FormDialog>

        <ConfirmDialog
            v-if="asking"
            v-model:open="askingOpen"
            :title="asking.title"
            :description="asking.description"
            :confirm-label="asking.confirmLabel"
            :destructive="asking.destructive"
            @confirm="asking.go()"
        />
        <DraftRunDialog
            v-if="draftRun"
            v-model:open="draftRunOpen"
            :action="draftRun.action"
            :hostname="draftRun.hostname"
            :data="draftRun.data"
            @started="draftRun.started()"
        />
    </div>
</template>
