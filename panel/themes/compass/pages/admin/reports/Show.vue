<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    useReports,
    useReportCells,
    screenLinks,
    type ReportsProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Reports', href: screenLinks.reportsIndex() }],
    },
});
const props = defineProps<ReportsProps>();
const { page, chosen, reports, destination, options, csvHref } =
    useReports(props);
const { format } = useReportCells();
</script>
<template>
    <section class="compass-panel space-y-4" data-compass="admin/reports/Show">
        <Head :title="$t(page.title)" />
        <h1>{{ $t(page.title) }}</h1>
        <p>{{ $t(page.description) }}</p>
        <nav class="flex gap-3">
            <Link
                v-for="item in reports"
                :key="item.key"
                :href="destination(item.key)"
                :aria-current="item.key === report ? 'page' : undefined"
                >{{ $t(item.title) }}</Link
            >
        </nav>
        <label v-for="(filter, key) in filterOptions" :key="key"
            >{{ filter.label
            }}<select v-model="chosen[key]">
                <option
                    v-for="o in options(filter)"
                    :key="o.value"
                    :value="o.value"
                >
                    {{ o.label }}
                </option>
            </select></label
        >
        <article v-for="table in tables" :key="table.key" class="overflow-auto">
            <h2>{{ table.title }}</h2>
            <p>{{ table.description }}</p>
            <a download :href="csvHref(table)">{{ $t('CSV') }}</a>
            <table v-if="table.rows.length">
                <thead>
                    <tr>
                        <th v-for="c in table.columns" :key="c.key">
                            {{ c.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in table.rows" :key="i">
                        <td v-for="c in table.columns" :key="c.key">
                            <Link
                                v-if="
                                    c.type === 'server' &&
                                    typeof row.server_uuid === 'string'
                                "
                                :href="screenLinks.showServer(row.server_uuid)"
                                >{{ row[c.key] }}</Link
                            ><template v-else>{{
                                format(c.type, row[c.key], row)
                            }}</template>
                        </td>
                    </tr>
                </tbody>
                <tfoot v-if="table.totals">
                    <tr>
                        <td v-for="c in table.columns" :key="c.key">
                            {{
                                format(
                                    c.type,
                                    table.totals[c.key],
                                    table.totals,
                                )
                            }}
                        </td>
                    </tr>
                </tfoot>
            </table>
            <p v-else>{{ $t('Nothing to report.') }}</p>
            <p v-if="table.row_count > table.rows.length">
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
        </article>
    </section>
</template>
