<script setup lang="ts">
import {
    useInternalNotes,
    useLocale,
    type InternalNotesProps,
} from '@proxmotion/theme-sdk';
const props = defineProps<InternalNotesProps>();
const { t } = useLocale();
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
    <section class="grid gap-3" data-test="internal-notes">
        <h2>{{ t('Internal notes') }}</h2>
        <p>
            {{
                t(
                    'Only administrators see these, never customers or billing systems. Do not write passwords here.',
                )
            }}
        </p>
        <button v-if="canWrite" @click="add">{{ t('Add note') }}</button>
        <p v-if="notes.length === 0">{{ t('No notes yet.') }}</p>
        <article v-for="note in notes" :key="note.uuid" class="border p-3">
            <p>
                <strong v-if="note.is_pinned">{{ t('Pinned') }} · </strong
                >{{ note.author }} · {{ formatDateTime(note.created_at) }}
                <span v-if="note.edited_at">{{
                    t('edited by :name, :time', {
                        name: note.edited_by ?? '?',
                        time: formatDateTime(note.edited_at),
                    })
                }}</span>
            </p>
            <p class="break-words whitespace-pre-wrap">{{ note.body }}</p>
            <button v-if="canWrite" @click="edit(note)">
                {{ t('Edit note') }}
            </button>
            <button v-if="canDelete" @click="deleting = note">
                {{ t('Delete note') }}
            </button>
            <div v-if="deleting?.uuid === note.uuid" role="alert">
                <p>{{ t('Delete this note?') }}</p>
                <button :disabled="processing" @click="deleting = null">
                    {{ t('Cancel') }}
                </button>
                <button :disabled="processing" @click="remove">
                    {{ t('Delete') }}
                </button>
            </div>
        </article>
        <form v-if="open" class="grid gap-3" @submit.prevent="submit">
            <h3>{{ t(editing ? 'Edit note' : 'Add note') }}</h3>
            <label
                >{{ t('Note')
                }}<textarea v-model="form.body" rows="6" maxlength="5000" />
            </label>
            <p v-if="form.errors.body" role="alert">{{ form.errors.body }}</p>
            <label
                ><input v-model="form.is_pinned" type="checkbox" />{{
                    t('Pin: always listed first and shown on the overview')
                }}</label
            >
            <button type="button" @click="open = false">
                {{ t('Cancel') }}
            </button>
            <button :disabled="form.processing || form.body.trim() === ''">
                {{ t('Save') }}
            </button>
        </form>
    </section>
</template>
