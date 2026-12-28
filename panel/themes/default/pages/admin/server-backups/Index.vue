<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBackupOverview,
    useFormatters,
    useLocale,
    usePermissions,
    type BackupOverviewProps,
} from '@proxmotion/theme-sdk';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Server backups', href: screenLinks.allServerBackups() },
        ],
    },
});
const props = defineProps<BackupOverviewProps>();
const {
    rows,
    storages: places,
    storageNames,
    scheduleLabels,
    stateLabels,
    form,
    apply,
    show,
} = useBackupOverview(props);
const { t } = useLocale();
const { formatBytes, formatDateTime, formatPercent } = useFormatters();
const time = (value: string | null) =>
    value === null ? t('Never') : formatDateTime(value);
const { can } = usePermissions();
</script>

<template>
    <Head title="Server backups" />
    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                title="Server backups"
                description="Every backup the panel took of its servers. About once an hour each storage is asked whether it still has them and, on a Proxmox Backup Server, whether they passed verification. Backups are taken and restored on the page of the server."
            />
            <Button v-if="can('nodes.view')" variant="outline" as-child>
                <Link :href="screenLinks.storageCapabilities()">{{
                    $t('Storage capabilities')
                }}</Link>
            </Button>
        </div>

        <section class="grid gap-3">
            <h2 class="font-medium">{{ $t('Backup storages') }}</h2>
            <p
                v-if="!places.length"
                class="rounded-lg border border-dashed p-6 text-center text-sm"
            >
                {{
                    $t(
                        'No storage takes backups yet. Tick Use for backups on a storage of the cluster page.',
                    )
                }}
            </p>
            <ul v-else class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li
                    v-for="place in places"
                    :key="`${place.cluster.uuid}/${place.name}/${place.node?.uuid}`"
                    class="grid content-start gap-1 rounded-lg border p-3 text-sm"
                    data-test="backup-storage"
                >
                    <strong class="break-words">{{ place.name }}</strong>
                    <p class="text-muted-foreground">
                        {{ place.cluster.name
                        }}<template v-if="place.node">
                            · {{ place.node.name }}</template
                        >
                        ·
                        {{
                            place.type === 'pbs'
                                ? 'Proxmox Backup Server'
                                : place.type
                        }}
                    </p>
                    <p
                        v-if="place.datastore"
                        class="break-all text-muted-foreground"
                    >
                        {{ $t('Datastore: :name', { name: place.datastore }) }}
                    </p>
                    <p v-if="!place.available" class="text-destructive">
                        {{ $t('Not available') }}
                    </p>
                    <p
                        v-else-if="!place.use_for_backups"
                        class="text-muted-foreground"
                    >
                        {{ $t('New backups go elsewhere') }}
                    </p>
                    <template v-if="place.percent !== null">
                        <div
                            class="h-1.5 overflow-hidden rounded-full bg-muted"
                        >
                            <div
                                class="h-full rounded-full bg-primary"
                                :style="{
                                    width: Math.min(100, place.percent) + '%',
                                }"
                            />
                        </div>
                        <p class="tabular-nums">
                            {{ formatBytes(place.used_bytes ?? 0) }} /
                            {{ formatBytes(place.total_bytes ?? 0) }} ({{
                                formatPercent(place.percent)
                            }})
                        </p>
                    </template>
                    <p class="tabular-nums">
                        {{
                            $t('Backups: :count (:size)', {
                                count: String(place.backups),
                                size: formatBytes(place.backup_bytes),
                            })
                        }}
                    </p>
                    <p
                        v-if="place.backups"
                        class="text-xs text-muted-foreground"
                    >
                        {{
                            $t('Last compared: :time', {
                                time: time(place.checked_at),
                            })
                        }}
                    </p>
                </li>
            </ul>
        </section>

        <section v-if="late.data.length" class="grid gap-3" data-test="late">
            <h2 class="font-medium">
                {{ $t('Servers behind their backup schedule') }}
            </h2>
            <ul class="grid gap-2 text-sm">
                <li
                    v-for="server in late.data"
                    :key="server.uuid"
                    class="flex flex-wrap justify-between gap-2 rounded-md border px-3 py-2"
                >
                    <Link
                        :href="screenLinks.serverBackups(server.uuid)"
                        class="break-all underline underline-offset-4"
                        >{{ server.hostname }}</Link
                    >
                    <span class="text-muted-foreground"
                        >{{ $t(scheduleLabels[server.schedule]) }} ·
                        {{
                            $t('Last backup: :time', {
                                time: time(server.last_at),
                            })
                        }}</span
                    >
                </li>
            </ul>
            <Pagination :paginator="late" />
        </section>

        <section class="grid gap-3">
            <h2 class="font-medium">{{ $t('Backups') }}</h2>
            <form class="flex flex-col gap-3" @submit.prevent="apply">
                <div
                    class="flex flex-wrap gap-1"
                    role="group"
                    :aria-label="$t('State')"
                >
                    <Button
                        size="sm"
                        :variant="
                            filters.state === state ? 'default' : 'outline'
                        "
                        v-for="(label, state) in stateLabels"
                        :key="state"
                        type="button"
                        :aria-pressed="filters.state === state"
                        :data-test="`state-${state}`"
                        @click="show(state)"
                        >{{ $t(label) }} ({{ counts[state] }})</Button
                    >
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="grid w-full gap-1.5 text-sm sm:w-72"
                        >{{ $t('Search') }}
                        <Input
                            v-model="form.search"
                            type="search"
                            :placeholder="$t('Hostname or label')"
                        />
                    </label>
                    <label
                        v-if="storageNames.length > 1"
                        class="grid w-full gap-1.5 text-sm sm:w-52"
                        >{{ $t('Storage') }}
                        <select
                            v-model="form.storage"
                            class="native-select h-9 w-full rounded-md border px-3 text-sm"
                            @change="apply"
                        >
                            <option value="">{{ $t('Any') }}</option>
                            <option
                                v-for="name in storageNames"
                                :key="name"
                                :value="name"
                            >
                                {{ name }}
                            </option>
                        </select>
                    </label>
                    <label
                        v-if="clusters.length > 1"
                        class="grid w-full gap-1.5 text-sm sm:w-52"
                        >{{ $t('Cluster') }}
                        <select
                            v-model="form.cluster"
                            class="native-select h-9 w-full rounded-md border px-3 text-sm"
                            @change="apply"
                        >
                            <option value="">{{ $t('Any') }}</option>
                            <option
                                v-for="cluster in clusters"
                                :key="cluster.value"
                                :value="cluster.value"
                            >
                                {{ cluster.label }}
                            </option>
                        </select>
                    </label>
                    <Button type="submit" variant="outline">{{
                        $t('Search')
                    }}</Button>
                </div>
            </form>
            <p
                v-if="!rows.length"
                class="rounded-lg border border-dashed p-8 text-center"
            >
                {{ $t('No backup matches.') }}
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">{{ $t('Server') }}</th>
                            <th class="px-3 py-2">{{ $t('Taken') }}</th>
                            <th class="px-3 py-2">{{ $t('Size') }}</th>
                            <th class="px-3 py-2">{{ $t('Storage') }}</th>
                            <th class="px-3 py-2">{{ $t('State') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.id"
                            class="border-t align-top"
                            data-test="listed-backup"
                        >
                            <td class="px-3 py-2">
                                <Link
                                    :href="
                                        screenLinks.serverBackups(
                                            row.server.uuid,
                                        )
                                    "
                                    class="font-medium break-all hover:underline"
                                    >{{ row.server.hostname }}</Link
                                >
                                <p
                                    class="text-xs break-words text-muted-foreground"
                                >
                                    {{
                                        row.label ??
                                        (row.kind === 'scheduled'
                                            ? $t('Scheduled backup')
                                            : $t('No label'))
                                    }}<template v-if="row.os_template">
                                        · {{ row.os_template }}</template
                                    ><template v-if="row.server.terminated">
                                        · {{ $t('Terminated') }}</template
                                    >
                                </p>
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                {{ time(row.created_at) }}
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                {{
                                    row.size_bytes === null
                                        ? $t('Not reported')
                                        : formatBytes(row.size_bytes)
                                }}
                            </td>
                            <td class="px-3 py-2">
                                <span class="break-words">{{
                                    row.storage
                                }}</span>
                                <p class="text-xs text-muted-foreground">
                                    {{ row.cluster.name }}
                                </p>
                            </td>
                            <td class="px-3 py-2">
                                <div class="flex flex-wrap gap-1">
                                    <StatusBadge
                                        v-for="mark in row.marks"
                                        :key="mark.label"
                                        :tone="mark.tone"
                                        :label="mark.label"
                                    />
                                </div>
                                <p v-if="row.missing_since" class="text-xs">
                                    {{
                                        $t('Missing since :time', {
                                            time: time(row.missing_since),
                                        })
                                    }}
                                </p>
                                <p
                                    v-else-if="row.unrestorable_reason"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ row.unrestorable_reason }}
                                </p>
                                <p
                                    v-if="!row.checked_at"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        $t('Not compared with its storage yet')
                                    }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination :paginator="backups" />
        </section>
    </div>
</template>
