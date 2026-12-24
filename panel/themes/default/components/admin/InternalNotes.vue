<script setup lang="ts">
import { Pencil, Pin, Plus, Trash2 } from '@lucide/vue';
import {
    useInternalNotes,
    type InternalNotesProps,
} from '@proxmotion/theme-sdk';
import FormDialog from '@/components/admin/FormDialog.vue';
import FormField from '@/components/admin/FormField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

/** Staff notes on a server, node or cluster (docs/adr/0091). */
const props = defineProps<InternalNotesProps>();
const {
    open,
    form,
    editing,
    deleting,
    processing,
    canWrite,
    canDelete,
    add,
    edit,
    submit,
    remove,
    formatDateTime,
} = useInternalNotes(props);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border p-4"
        data-test="internal-notes"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="font-medium">{{ $t('Internal notes') }}</h2>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'Only administrators see these, never customers or billing systems. Do not write passwords here.',
                        )
                    }}
                </p>
            </div>
            <Button
                v-if="canWrite"
                variant="outline"
                size="sm"
                data-test="note-add"
                @click="add"
            >
                <Plus class="h-4 w-4" />
                {{ $t('Add note') }}
            </Button>
        </div>

        <p v-if="notes.length === 0" class="text-sm text-muted-foreground">
            {{ $t('No notes yet.') }}
        </p>
        <ul v-else class="flex flex-col divide-y text-sm">
            <li
                v-for="note in notes"
                :key="note.uuid"
                class="flex flex-col gap-1 py-3 first:pt-0 last:pb-0"
                data-test="note"
            >
                <div class="flex items-start justify-between gap-2">
                    <p
                        class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground"
                    >
                        <span
                            v-if="note.is_pinned"
                            class="inline-flex items-center gap-1 text-foreground"
                        >
                            <Pin class="h-3 w-3" aria-hidden="true" />
                            {{ $t('Pinned') }}
                        </span>
                        <span>{{ note.author }}</span>
                        <span>{{ formatDateTime(note.created_at) }}</span>
                        <span v-if="note.edited_at">
                            {{
                                $t('edited by :name, :time', {
                                    name: note.edited_by ?? '?',
                                    time: formatDateTime(note.edited_at),
                                })
                            }}
                        </span>
                    </p>
                    <div class="flex shrink-0 gap-1">
                        <Button
                            v-if="canWrite"
                            variant="ghost"
                            size="icon"
                            class="size-8"
                            :aria-label="$t('Edit note')"
                            @click="edit(note)"
                        >
                            <Pencil class="h-4 w-4" />
                        </Button>
                        <Button
                            v-if="canDelete"
                            variant="ghost"
                            size="icon"
                            class="size-8"
                            :aria-label="$t('Delete note')"
                            @click="deleting = note"
                        >
                            <Trash2 class="h-4 w-4" />
                        </Button>
                    </div>
                </div>
                <p class="break-words whitespace-pre-wrap">{{ note.body }}</p>
            </li>
        </ul>

        <FormDialog
            v-model:open="open"
            :title="editing ? 'Edit note' : 'Add note'"
            submit-label="Save"
            :processing="form.processing"
            :submit-disabled="form.body.trim() === ''"
            @submit="submit"
        >
            <FormField label="Note" for="note_body" :error="form.errors.body">
                <textarea
                    id="note_body"
                    v-model="form.body"
                    rows="6"
                    maxlength="5000"
                    class="w-full rounded-md border bg-transparent px-3 py-2 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                />
            </FormField>
            <div class="flex items-center gap-2">
                <Checkbox id="note_pinned" v-model="form.is_pinned" />
                <Label for="note_pinned">{{
                    $t('Pin: always listed first and shown on the overview')
                }}</Label>
            </div>
        </FormDialog>

        <FormDialog
            :open="deleting !== null"
            title="Delete this note?"
            description="The note is gone for every administrator. The activity log keeps that it was deleted, not its text."
            submit-label="Delete"
            destructive
            :processing="processing"
            @update:open="(value: boolean) => !value && (deleting = null)"
            @submit="remove"
        >
            <p
                class="line-clamp-4 text-sm break-words whitespace-pre-wrap text-muted-foreground"
            >
                {{ deleting?.body }}
            </p>
        </FormDialog>
    </section>
</template>
