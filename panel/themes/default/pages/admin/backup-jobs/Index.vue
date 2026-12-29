<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    screenLinks,
    useBackupJobs,
    useFormatters,
    useLocale,
    type BackupJobsProps,
} from '@proxmotion/theme-sdk';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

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
</script>

<template>
    <Head title="Backup jobs" />
    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Backup jobs"
            description="The backup and replication jobs set up in Proxmox for the servers of the panel, read with each sync, next to the backups the panel schedules itself. The panel never changes a job of Proxmox."
        />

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
                    <StatusBadge
                        v-for="badge in source.badges"
                        :key="badge.label"
                        :tone="badge.tone"
                        :label="badge.label"
                    />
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
                <Button
                    size="sm"
                    :variant="choice.active ? 'default' : 'outline'"
                    v-for="choice in choices"
                    :key="choice.key"
                    type="button"
                    :aria-pressed="choice.active"
                    :data-test="`show-${choice.key}`"
                    @click="show(choice.key)"
                    >{{ $t(choice.label) }} ({{ choice.count }})</Button
                >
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
                        <StatusBadge
                            v-for="badge in job.badges"
                            :key="badge.label"
                            :tone="badge.tone"
                            :label="badge.label"
                        />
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
            <Pagination :paginator="jobs" />
        </section>
    </div>
</template>
