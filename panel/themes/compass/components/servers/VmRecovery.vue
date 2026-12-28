<script setup lang="ts">
import {
    useLocale,
    type ServerDetailsProps,
    type useServerDetails,
} from '@proxmotion/theme-sdk';
const props = defineProps<{
    page: ServerDetailsProps;
    details: ReturnType<typeof useServerDetails>;
}>();
const { t } = useLocale();
const server = props.page.server.uuid;
import { useServerBackups, useServerSnapshots } from '@proxmotion/theme-sdk';
const target = {
    server,
    get hostname() {
        return props.page.server.hostname;
    },
};
const b = useServerBackups({
    server,
    get hostname() {
        return target.hostname;
    },
    get backups() {
        return props.page.backups;
    },
    get terminated() {
        return props.page.server.status === 'terminated';
    },
    get busy() {
        return props.details.backupBusy.value;
    },
    get disabled() {
        return (
            props.details.vmBlocked.value || props.details.snapshotBusy.value
        );
    },
});
const s = useServerSnapshots({
    server,
    get hostname() {
        return target.hostname;
    },
    get snapshots() {
        return props.page.snapshots;
    },
    get busy() {
        return props.details.snapshotBusy.value;
    },
    get disabled() {
        return props.details.vmBlocked.value || props.details.backupBusy.value;
    },
});
</script>
<template>
    <section class="grid gap-5 md:grid-cols-2">
        <fieldset
            v-if="page.server.status !== 'terminated'"
            :disabled="
                details.vmBlocked.value ||
                details.backupBusy.value ||
                details.snapshotBusy.value
            "
        >
            <legend>{{ t('Snapshots') }}</legend>
            <p>{{ page.snapshots.unavailable }}</p>

            <button
                :disabled="s.full.value || !!page.snapshots.unavailable"
                @click="s.openTake"
            >
                {{ t('Create') }}
            </button>
            <form v-if="s.taking.value" @submit.prevent="s.take">
                <input
                    v-model="s.takeForm.label"
                    :aria-label="t('Label')"
                /><button>{{ t('Save') }}</button>{{ s.takeForm.errors.label }}
            </form>

            <article v-for="item in s.items.value" :key="item.id">
                {{ item.label }} · {{ s.formatDateTime(item.created_at) }}
                <button
                    :disabled="!!item.rollback_blocked"
                    @click="s.startRollback(item)"
                >
                    {{ t('Roll back') }}
                </button>
                <small v-if="item.rollback_blocked">{{
                    item.rollback_blocked
                }}</small>
            </article>
            <form v-if="s.rollbackOpen.value" @submit.prevent="s.rollback">
                <p>
                    {{
                        t(
                            'Everything written to the disk since the snapshot is lost, and apps installed since are removed. The root password becomes the one of that time.',
                        )
                    }}
                </p>
                <strong>{{ s.rollingBack.value?.label }}</strong>
                <label
                    >{{ page.server.hostname
                    }}<input
                        v-model="s.rollbackForm.confirm_hostname"
                        autocomplete="off"
                /></label>
                <button type="button" @click="s.rollbackOpen.value = false">
                    {{ t('Cancel') }}
                </button>
                <button
                    :disabled="
                        !s.confirmsHostname(
                            s.rollbackForm.confirm_hostname,
                            page.server.hostname,
                        )
                    "
                >
                    {{ t('Roll back') }}</button
                >{{ s.rollbackForm.errors.confirm_hostname }}
            </form>
        </fieldset>
        <fieldset
            :disabled="
                details.vmBlocked.value ||
                details.backupBusy.value ||
                details.snapshotBusy.value
            "
        >
            <legend>{{ t('Backups') }}</legend>
            <p>{{ page.backups.unavailable }}</p>
            <template v-if="page.server.status !== 'terminated'">
                <button
                    :disabled="b.full.value || !!page.backups.unavailable"
                    @click="b.openTake"
                >
                    {{ t('Create') }}
                </button>
                <form v-if="b.taking.value" @submit.prevent="b.take">
                    <p v-if="b.stale.value">
                        {{
                            t(
                                'The backup list has changed. Review the oldest scheduled backup and confirm again.',
                            )
                        }}
                    </p>
                    <p v-else-if="b.warning.value" class="break-words">
                        {{ b.warning.value }}
                    </p>
                    <input
                        v-model="b.takeForm.label"
                        :aria-label="t('Label')"
                    />
                    <button
                        :disabled="
                            b.stale.value ||
                            b.full.value ||
                            b.takeForm.processing
                        "
                    >
                        {{
                            b.warning.value
                                ? t('Delete and take backup')
                                : t('Save')
                        }}
                    </button>
                    {{ b.takeForm.errors.label }}
                </form>
            </template>
            <article v-for="item in b.items.value" :key="item.id">
                {{ item.label }} · {{ b.formatDateTime(item.created_at) }}
                <small v-for="mark in b.marks(item)" :key="mark.label"
                    >· {{ t(mark.label) }}
                </small>
                <small v-if="item.unrestorable_reason">{{
                    item.unrestorable_reason
                }}</small>
                <button
                    v-if="
                        page.server.status !== 'terminated' && item.restorable
                    "
                    @click="b.startRestore(item)"
                >
                    {{ t('Restore') }}
                </button>
            </article>
            <form v-if="b.restoreOpen.value" @submit.prevent="b.restore">
                <p>
                    {{
                        t(
                            'Everything written to the disk since the backup is lost, the snapshots are deleted and apps installed since are removed. The operating system and root password become those of the backup.',
                        )
                    }}
                </p>
                <strong>{{ b.restoring.value?.label }}</strong>
                <label
                    >{{ page.server.hostname
                    }}<input
                        v-model="b.restoreForm.confirm_hostname"
                        autocomplete="off"
                /></label>
                <button type="button" @click="b.restoreOpen.value = false">
                    {{ t('Cancel') }}
                </button>
                <button
                    :disabled="
                        !b.confirmsHostname(
                            b.restoreForm.confirm_hostname,
                            page.server.hostname,
                        )
                    "
                >
                    {{ t('Restore') }}</button
                >{{ b.restoreForm.errors.confirm_hostname }}
            </form>
            <p v-if="page.server.status !== 'terminated'">
                {{ t(b.BACKUP_SCHEDULE_LABELS[b.schedule.value.effective]) }} ·
                {{ b.schedule.value.timezone }}
                {{ b.schedule.value.blocked ?? b.nextScheduled.value }}
            </p>
            <button
                v-if="page.server.status !== 'terminated'"
                @click="b.openSchedule"
            >
                {{ t('Backup schedule') }}
            </button>
            <form v-if="b.scheduling.value" @submit.prevent="b.saveSchedule">
                <select
                    v-model="b.scheduleForm.schedule"
                    :aria-label="t('Backup schedule')"
                >
                    <option
                        v-for="choice in b.scheduleOptions.value"
                        :key="choice.value"
                        :value="choice.value"
                    >
                        {{ choice.label }}
                    </option></select
                ><button>{{ t('Save') }}</button>
            </form>
        </fieldset>
    </section>
</template>
