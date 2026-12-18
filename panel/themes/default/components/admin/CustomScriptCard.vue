<script setup lang="ts">
import {
    ArrowDown,
    ArrowUp,
    Pencil,
    Play,
    Save,
    Trash2,
    Upload,
} from '@lucide/vue';
import DeletePrompt from '@/components/admin/DeletePrompt.vue';
import ConfirmDialog from '@/components/admin/ConfirmDialog.vue';
import DraftRunDialog from '@/components/admin/DraftRunDialog.vue';
import GuestScriptRuns from '@/components/admin/GuestScriptRuns.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import CodeEditor from '@/components/apps/CodeEditor.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    useCustomScript,
    type CustomScriptCardProps,
    type CustomScript,
} from '@proxmotion/theme-sdk';

/**
 * One administrator's script of an OS template (docs/adr/0043): its triggers,
 * the editor with draft and publish (docs/adr/0023), trial runs on a server
 * of the template and the latest runs.
 */
const props = defineProps<CustomScriptCardProps>();

const emit = defineEmits<{
    edit: [script: CustomScript];
    started: [after: string | null];
}>();

const {
    form,
    tryOn,
    moveTo,
    draftRun,
    draftRunOpen,
    tryScript,
    asking,
    askingOpen,
    askPublish,
    askDiscard,
    bytes,
    remove,
    save,
    publishDraft,
    discardDraft,
} = useCustomScript(props, (after) => emit('started', after));
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="custom-script"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="grid gap-1">
                <h3 class="flex flex-wrap items-center gap-2 font-medium">
                    {{ script.name }}
                    <StatusBadge
                        v-if="script.content === null"
                        tone="neutral"
                        label="Not published"
                    />
                    <StatusBadge
                        v-if="script.draft !== null"
                        tone="neutral"
                        label="Draft"
                    />
                </h3>
                <p class="flex flex-wrap gap-1 text-xs text-muted-foreground">
                    <span v-if="!script.manual && !script.events.length">{{
                        $t('No trigger: it only runs in trials.')
                    }}</span>
                    <span
                        v-if="script.manual"
                        class="rounded-md border px-1.5 py-0.5"
                        >{{ $t('Run by hand') }}</span
                    >
                    <span
                        v-for="event in script.events"
                        :key="event"
                        class="rounded-md border px-1.5 py-0.5"
                        >{{
                            $t('After: :event', {
                                event: $t(eventTitles[event]),
                            })
                        }}</span
                    >
                </p>
            </div>
            <div class="flex items-center gap-1">
                <Button
                    variant="ghost"
                    size="icon"
                    :disabled="first"
                    :aria-label="$t('Move up')"
                    :title="$t('Move up')"
                    @click="moveTo('up')"
                >
                    <ArrowUp class="h-4 w-4" />
                </Button>
                <Button
                    variant="ghost"
                    size="icon"
                    :disabled="last"
                    :aria-label="$t('Move down')"
                    :title="$t('Move down')"
                    @click="moveTo('down')"
                >
                    <ArrowDown class="h-4 w-4" />
                </Button>
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Edit name and triggers')"
                    :title="$t('Edit name and triggers')"
                    @click="emit('edit', script)"
                >
                    <Pencil class="h-4 w-4" />
                </Button>
                <DeletePrompt
                    :submit="remove"
                    :name="script.name"
                    description="It no longer runs on any server. Its earlier runs stay in the logs."
                />
            </div>
        </div>

        <CodeEditor
            v-model="form.script"
            :language="template.platform === 'windows' ? 'powershell' : 'shell'"
            :aria-label="script.name"
            :placeholder="
                template.platform === 'windows' ? '# PowerShell' : '#!/bin/sh'
            "
        />
        <p v-if="form.errors.script" class="text-sm text-status-danger-text">
            {{ form.errors.script }}
        </p>
        <p
            v-if="script.draft !== null"
            class="text-sm text-status-warning-text"
        >
            {{
                script.content === null
                    ? $t(
                          'Nothing runs this script until you publish the draft; trial runs use the draft.',
                      )
                    : $t(
                          'You are editing a draft. Operations keep running the published script until you publish the draft; trial runs use the draft.',
                      )
            }}
        </p>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                :disabled="form.processing || !form.isDirty"
                @click="save()"
            >
                <Save class="h-4 w-4" />
                {{ $t('Save draft') }}
            </Button>
            <Button
                v-if="script.draft !== null"
                variant="outline"
                :disabled="form.isDirty"
                :title="form.isDirty ? $t('Save the script first.') : undefined"
                @click="askPublish(publishDraft)"
            >
                <Upload class="h-4 w-4" />
                {{ $t('Publish') }}
            </Button>
            <Button
                v-if="script.draft !== null && script.content !== null"
                variant="outline"
                @click="askDiscard(discardDraft)"
            >
                <Trash2 class="h-4 w-4" />
                {{ $t('Discard draft') }}
            </Button>
            <span class="text-xs text-muted-foreground">
                {{
                    $t(':used of :max bytes', {
                        used: String(bytes(form.script)),
                        max: String(maxBytes),
                    })
                }}
            </span>

            <div class="ml-auto flex flex-wrap items-center gap-2">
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
                        <Checkbox v-model="tryOn.trace" />
                        {{ $t('Trace commands') }}
                    </label>
                    <NativeSelect
                        v-model="tryOn.server"
                        :options="servers"
                        :aria-label="$t('Server')"
                        class="w-56"
                    />
                    <Button
                        variant="outline"
                        :disabled="!tryOn.server || form.isDirty"
                        :title="
                            form.isDirty
                                ? $t('Save the script first.')
                                : undefined
                        "
                        @click="tryScript"
                    >
                        <Play class="h-4 w-4" />
                        {{
                            script.draft !== null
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

        <GuestScriptRuns :runs="runs" />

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
            :form="draftRun"
        />
    </section>
</template>
