<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBackupJobs,
    useFormatters,
    useLocale,
    usePagination,
    type BackupJobsProps,
} from '@proxmotion/theme-sdk';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Backup jobs', href: screenLinks.backupJobs() }],
    },
});
const props = defineProps<BackupJobsProps>();
const { rows, sources, filters: choices, show } = useBackupJobs(props);
const { t } = useLocale();
const { formatDateTime } = useFormatters();
const time = (value: string | null) =>
    value === null ? t('Never') : formatDateTime(value);
const pages = usePagination(() => props.jobs);
</script>

<template>
    <Head :title="$t('Backup jobs')" />
    <section data-compass="backup-jobs/Index" class="compass-panel grid gap-4">
        <h1>{{ $t('Backup jobs') }}</h1>
        <p>
            {{
                $t(
                    'The backup and replication jobs set up in Proxmox for the servers of the panel, read with each sync, next to the backups the panel schedules itself. The panel never changes a job of Proxmox.',
                )
            }}
        </p>

        <p class="rounded-lg border p-3 text-sm" data-test="proof">
            {{
                $t(
                    'An archive on the storage does not prove that it can be restored. Only a restore does: try one now and then. The panel does not know of restores made in Proxmox.',
                )
            }}
        </p>

        <section v-if="sources.length" class="grid gap-3 lg:grid-cols-2">
            <article
                v-for="source in sources"
                :key="source.key"
                class="grid content-start gap-2 rounded-lg border p-3 text-sm"
                :data-test="`source-${source.key}`"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium">{{ $t(source.title) }}</h2>
                    <span
                        v-for="badge in source.badges"
                        :key="badge.label"
                        class="rounded border px-1.5 text-xs"
                        :class="{ 'text-destructive': badge.tone === 'danger' }"
                        >{{ $t(badge.label) }}</span
                    >
                </div>
                <p v-for="note in source.notes" :key="note">{{ note }}</p>
                <dl class="grid gap-1">
                    <div
                        v-for="item in source.times"
                        :key="item.label"
                        class="flex flex-wrap justify-between gap-2"
                    >
                        <dt class="text-muted-foreground">
                            {{ $t(item.label) }}
                        </dt>
                        <dd class="tabular-nums">{{ time(item.at) }}</dd>
                    </div>
                    <div
                        v-if="source.duration"
                        class="flex flex-wrap justify-between gap-2"
                    >
                        <dt class="text-muted-foreground">
                            {{ $t('Duration') }}
                        </dt>
                        <dd class="tabular-nums">{{ source.duration }}</dd>
                    </div>
                </dl>
                <Link
                    :href="
                        source.key === 'servers'
                            ? screenLinks.allServerBackups()
                            : screenLinks.panelBackups()
                    "
                    class="underline underline-offset-4"
                    >{{ $t('Open') }}</Link
                >
            </article>
        </section>

        <section class="grid gap-3">
            <h2 class="font-medium">{{ $t('Jobs of Proxmox') }}</h2>
            <div
                class="flex flex-wrap gap-1"
                role="group"
                :aria-label="$t('State')"
            >
                <button
                    v-for="choice in choices"
                    :key="choice.key"
                    type="button"
                    :aria-pressed="choice.active"
                    :data-test="`show-${choice.key}`"
                    @click="show(choice.key)"
                >
                    {{ $t(choice.label) }} ({{ choice.count }})
                </button>
            </div>
            <p
                v-if="!rows.length"
                class="rounded-lg border border-dashed p-8 text-center text-sm"
            >
                {{
                    counts.all
                        ? $t('No job matches.')
                        : $t(
                              'Proxmox has no backup or replication job for the servers of the panel, or its clusters were not synced yet.',
                          )
                }}
            </p>
            <ul v-else class="grid gap-3 xl:grid-cols-2">
                <li
                    v-for="job in rows"
                    :key="job.id"
                    class="grid content-start gap-2 rounded-lg border p-3 text-sm"
                    data-test="backup-job"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <strong class="break-all">{{ job.name }}</strong>
                        <span class="text-muted-foreground">{{
                            $t(job.kindLabel)
                        }}</span>
                        <span
                            v-for="badge in job.badges"
                            :key="badge.label"
                            class="rounded border px-1.5 text-xs"
                            :class="{
                                'text-destructive': badge.tone === 'danger',
                            }"
                            >{{ $t(badge.label) }}</span
                        >
                    </div>
                    <p class="break-words text-muted-foreground">
                        {{ job.cluster.name
                        }}<template v-if="job.node">
                            · {{ job.node.name }} → {{ job.target }}</template
                        ><template v-if="job.storage">
                            ·
                            {{
                                $t('Storage: :name', { name: job.storage })
                            }}</template
                        >
                        ·
                        {{
                            $t('Servers: :count', { count: String(job.guests) })
                        }}
                    </p>
                    <p v-for="problem in job.problems" :key="problem">
                        {{ problem }}
                    </p>
                    <p
                        v-if="job.last_error"
                        class="break-words text-destructive"
                    >
                        {{ job.last_error }}
                    </p>
                    <dl class="grid gap-1">
                        <div class="flex flex-wrap justify-between gap-2">
                            <dt class="text-muted-foreground">
                                {{ $t('Schedule') }}
                            </dt>
                            <dd class="break-all">{{ job.schedule ?? '–' }}</dd>
                        </div>
                        <div
                            v-for="item in job.times"
                            :key="item.label"
                            class="flex flex-wrap justify-between gap-2"
                        >
                            <dt class="text-muted-foreground">
                                {{ $t(item.label) }}
                            </dt>
                            <dd class="tabular-nums">{{ time(item.at) }}</dd>
                        </div>
                        <div
                            v-if="job.duration"
                            class="flex flex-wrap justify-between gap-2"
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('Duration') }}
                            </dt>
                            <dd class="tabular-nums">{{ job.duration }}</dd>
                        </div>
                        <div
                            v-if="job.next_at"
                            class="flex flex-wrap justify-between gap-2"
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('Next run') }}
                            </dt>
                            <dd class="tabular-nums">
                                {{ time(job.next_at) }}
                            </dd>
                        </div>
                        <div
                            v-if="job.kind === 'backup'"
                            class="flex flex-wrap justify-between gap-2"
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('Archives of the last run') }}
                            </dt>
                            <dd class="tabular-nums" data-test="archives">
                                {{
                                    job.archives
                                        ? $t(':found of :expected', {
                                              found: String(job.archives.found),
                                              expected: String(
                                                  job.archives.expected,
                                              ),
                                          })
                                        : $t('Not checked')
                                }}
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-if="job.archives?.missing.length"
                        class="text-xs break-words text-muted-foreground"
                    >
                        {{
                            $t('Without an archive (VMID): :list', {
                                list: job.archives.missing.join(', '),
                            })
                        }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{
                            $t('Last read: :time', {
                                time: time(job.checked_at),
                            })
                        }}
                    </p>
                </li>
            </ul>
            <nav
                v-if="pages.visible.value"
                class="compass-pager"
                data-compass="pager"
                :aria-label="$t('Pagination')"
            >
                <template
                    v-for="link in [pages.previous.value, pages.next.value]"
                    :key="link.label"
                >
                    <span
                        v-if="link === pages.next.value"
                        aria-current="page"
                        >{{
                            $t('Page :page', {
                                page: String(pages.current.value),
                            })
                        }}</span
                    >
                    <Link v-if="link.url" :href="link.url">{{
                        $t(link.label)
                    }}</Link>
                    <span v-else aria-disabled="true">{{
                        $t(link.label)
                    }}</span>
                </template>
            </nav>
        </section>
    </section>
</template>
