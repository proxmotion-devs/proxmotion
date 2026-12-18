<script setup lang="ts">
import {
    screenLinks,
    useReportCells,
    type ReportTable,
    type ServerStatus,
} from '@proxmotion/theme-sdk';
import { Link } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import ServerStatusBadge from '@/components/admin/ServerStatusBadge.vue';
import { Button } from '@/components/ui/button';
defineProps<{ table: ReportTable; csvHref: string }>();
const { format, numeric: NUMERIC } = useReportCells();
</script>

<template>
    <section class="flex flex-col gap-3">
        <div class="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h3 class="font-medium">{{ table.title }}</h3>
                <p
                    v-if="table.description"
                    class="text-sm text-muted-foreground"
                >
                    {{ table.description }}
                </p>
            </div>
            <Button
                v-if="table.row_count > 0"
                variant="outline"
                size="sm"
                as-child
            >
                <a :href="csvHref" download>
                    <Download class="size-4" />
                    {{ $t('CSV') }}
                </a>
            </Button>
        </div>

        <div
            v-if="table.row_count > 0"
            class="overflow-x-auto rounded-xl border"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th
                            v-for="column in table.columns"
                            :key="column.key"
                            class="px-4 py-3 font-medium whitespace-nowrap"
                            :class="{
                                'text-right': NUMERIC.includes(column.type),
                            }"
                        >
                            {{ column.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(row, index) in table.rows"
                        :key="index"
                        class="border-t"
                    >
                        <td
                            v-for="column in table.columns"
                            :key="column.key"
                            class="px-4 py-2"
                            :class="{
                                'text-right whitespace-nowrap tabular-nums':
                                    NUMERIC.includes(column.type),
                                'max-w-md break-words': column.type === 'text',
                            }"
                        >
                            <Link
                                v-if="
                                    column.type === 'server' &&
                                    typeof row.server_uuid === 'string'
                                "
                                :href="screenLinks.showServer(row.server_uuid)"
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ row[column.key] }}
                            </Link>
                            <ServerStatusBadge
                                v-else-if="
                                    column.type === 'server_status' &&
                                    typeof row[column.key] === 'string'
                                "
                                :status="row[column.key] as ServerStatus"
                            />
                            <template v-else>
                                {{ format(column.type, row[column.key], row) }}
                            </template>
                        </td>
                    </tr>
                </tbody>
                <tfoot v-if="table.totals" class="border-t bg-muted/30">
                    <tr class="font-medium">
                        <td
                            v-for="(column, index) in table.columns"
                            :key="column.key"
                            class="px-4 py-2"
                            :class="{
                                'text-right whitespace-nowrap tabular-nums':
                                    NUMERIC.includes(column.type),
                            }"
                        >
                            {{
                                index === 0
                                    ? table.totals[column.key]
                                    : format(
                                          column.type,
                                          table.totals[column.key],
                                          table.totals,
                                      )
                            }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p
            v-else
            class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
        >
            {{ $t('Nothing to report.') }}
        </p>

        <p
            v-if="table.row_count > table.rows.length"
            class="text-xs text-muted-foreground"
        >
            {{
                $t(
                    'Showing the first :shown of :total rows; the CSV has all of them.',
                    {
                        shown: String(table.rows.length),
                        total: String(table.row_count),
                    },
                )
            }}
        </p>
    </section>
</template>
