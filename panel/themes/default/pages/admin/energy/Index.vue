<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    screenLinks,
    useEnergy,
    useFormatters,
    type EnergyProps,
} from '@proxmotion/theme-sdk';
import GuideBox from '@/components/admin/GuideBox.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Energy', href: screenLinks.energy() }],
    },
});

const props = defineProps<EnergyProps>();
const {
    periods,
    range,
    apply,
    bars,
    selected,
    choices,
    saveSource,
    pending,
    busy,
    error,
    editing,
    form,
    mode,
    confirm,
    open,
    submit,
    close,
    decimal,
    quality,
    costs,
} = useEnergy(props);
const { formatDateTime, formatPercent } = useFormatters();
</script>

<template>
    <Head :title="$t('Energy')" />
    <div class="flex min-w-0 flex-col gap-6 p-4 text-sm">
        <Heading
            title="Energy"
            description="Consumption and electricity cost by device."
        />
        <GuideBox id="energy" title="Reading these figures">
            <p>
                {{
                    $t(
                        'A meter measures energy. Input power gives an estimate. Choose one AC input per device and avoid counting the same feed twice.',
                    )
                }}
            </p>
            <p>
                {{
                    $t(
                        'Coverage is the share of elapsed time accounted for. Monthly projections need at least 80% coverage. A gap in a meter reading makes the split across hours uncertain.',
                    )
                }}
            </p>
        </GuideBox>
        <form class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
            <label class="grid gap-2">
                {{ $t('Period') }}
                <NativeSelect v-model="range.period" :options="periods" />
            </label>
            <template v-if="range.period === 'custom'">
                <label class="grid gap-2">
                    {{ $t('From') }}
                    <Input
                        v-model="range.from"
                        type="date"
                        :max="today"
                        required
                    />
                </label>
                <label class="grid gap-2">
                    {{ $t('To') }}
                    <Input
                        v-model="range.to"
                        type="date"
                        :min="range.from"
                        :max="today"
                        required
                    />
                </label>
            </template>
            <Button type="submit" variant="outline" :disabled="!!pending">
                <Spinner v-if="busy('period')" />
                {{ $t('Apply') }}
            </Button>
            <span class="py-2 text-muted-foreground">{{ timezone }}</span>
        </form>
        <p v-if="error && !mode" class="text-status-danger-text" role="alert">
            {{ error }}
        </p>
        <section class="grid gap-4 rounded-xl border p-4 tabular-nums">
            <div class="flex flex-wrap items-start gap-x-10 gap-y-4">
                <div>
                    <h2 class="text-muted-foreground">
                        {{ $t('Consumption') }}
                    </h2>
                    <p class="text-3xl font-semibold">
                        {{ decimal(summary.kwh) }} kWh
                    </p>
                    <p>{{ quality(summary) }}</p>
                </div>
                <div>
                    <p class="text-muted-foreground">{{ $t('Coverage') }}</p>
                    <p class="text-xl font-semibold">
                        {{
                            summary.coverage === null
                                ? '—'
                                : formatPercent(summary.coverage)
                        }}
                    </p>
                </div>
                <div v-if="summary.projection !== null">
                    <p class="text-muted-foreground">
                        {{ $t('Projected month') }}
                    </p>
                    <p class="text-xl font-semibold">
                        {{ decimal(summary.projection) }} kWh
                    </p>
                </div>
                <div>
                    <p class="text-muted-foreground">
                        {{ $t('Last reading') }}
                    </p>
                    {{ summary.last ? formatDateTime(summary.last) : '—' }}
                </div>
            </div>
            <div v-if="summary.amounts.length" class="overflow-x-auto">
                <table
                    class="w-full text-right [&_td]:px-3 [&_td]:py-2 [&_th]:p-3 [&_th]:font-medium"
                >
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th class="text-left">{{ $t('Currency') }}</th>
                            <th>kWh</th>
                            <th>{{ $t('Net') }}</th>
                            <th>{{ $t('VAT') }}</th>
                            <th>{{ $t('Gross') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="amount in summary.amounts"
                            :key="amount.currency ?? '-'"
                            class="border-t"
                        >
                            <td class="text-left">
                                {{ amount.currency ?? $t('No tariff') }}
                            </td>
                            <td>{{ decimal(amount.kwh) }}</td>
                            <td>{{ decimal(amount.net) }}</td>
                            <td>{{ decimal(amount.vat) }}</td>
                            <td class="font-medium">
                                {{ decimal(amount.gross) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-muted-foreground">
                {{ $t('No covered intervals in this period.') }}
            </p>
        </section>
        <figure v-if="bars.length" class="min-w-0 rounded-xl border p-4">
            <figcaption class="mb-4 text-base font-medium">
                {{ $t('Daily consumption (kWh)') }}
            </figcaption>
            <p
                v-if="bars.length === 1"
                class="border-l-4 border-primary pl-3 text-base font-medium tabular-nums"
                data-test="single-day"
            >
                {{ bars[0].text }}
            </p>
            <template v-else>
                <div class="overflow-x-auto">
                    <div
                        class="flex h-40 items-end justify-between gap-1 border-b"
                    >
                        <div
                            v-for="bar in bars"
                            :key="bar.date"
                            :title="bar.text"
                            :aria-label="bar.text"
                            role="img"
                            class="max-w-12 min-w-2 flex-1 rounded-t-sm"
                            :class="
                                bar.kwh === null
                                    ? 'border-b-2 border-dashed border-muted-foreground'
                                    : 'min-h-px bg-primary/80'
                            "
                            :style="{ height: bar.height + '%' }"
                        />
                    </div>
                </div>
                <div
                    class="mt-2 flex justify-between text-xs text-muted-foreground"
                >
                    <span>{{ bars[0].date }}</span>
                    <span v-if="bars.length > 1">{{
                        bars[bars.length - 1].date
                    }}</span>
                </div>
                <details class="mt-2">
                    <summary class="cursor-pointer py-2">
                        {{ $t('Daily figures') }}
                    </summary>
                    <ul class="max-h-48 overflow-y-auto tabular-nums">
                        <li v-for="bar in bars" :key="bar.date">
                            {{ bar.text }}
                        </li>
                    </ul>
                </details></template
            >
        </figure>
        <section class="grid min-w-0 gap-3">
            <h2 class="text-base font-medium">{{ $t('Devices') }}</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table
                    class="w-full text-left [&_td]:px-4 [&_td]:py-3 [&_th]:px-4 [&_th]:py-3 [&_th]:font-medium"
                >
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th>{{ $t('Device') }}</th>
                            <th>{{ $t('Energy source') }}</th>
                            <th>{{ $t('Consumption') }}</th>
                            <th>{{ $t('Gross') }}</th>
                            <th>{{ $t('Coverage') }}</th>
                            <th>{{ $t('Last reading') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in devices.data"
                            :key="row.uuid"
                            class="border-t hover:bg-muted/30"
                        >
                            <td>
                                <p class="font-medium">{{ row.device }}</p>
                                <p class="text-muted-foreground">
                                    {{ row.node ?? '—' }} ·
                                    {{ row.location ?? '—' }}
                                </p>
                                <p v-if="filters.period === 'cycle'">
                                    {{ $t('From') }} {{ row.from }}
                                </p>
                            </td>
                            <td>
                                <p class="mb-1 font-mono text-xs">
                                    {{ row.figure ?? '—' }}
                                </p>
                                <form
                                    v-if="editor"
                                    class="flex items-center gap-2"
                                    @submit.prevent="saveSource(row)"
                                >
                                    <NativeSelect
                                        v-model="selected[row.uuid]"
                                        :options="choices(row)"
                                        :aria-label="
                                            $t('Energy source for :name', {
                                                name: row.device,
                                            })
                                        "
                                        class="w-48"
                                    />
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        :disabled="
                                            !!pending ||
                                            selected[row.uuid] === row.source
                                        "
                                    >
                                        <Spinner v-if="busy(row.uuid)" />
                                        {{ $t('Save') }}
                                    </Button>
                                </form>
                            </td>
                            <td>
                                <p class="whitespace-nowrap">
                                    {{ decimal(row.kwh) }} kWh
                                </p>
                                <p
                                    class="text-xs"
                                    :class="{
                                        'text-status-warning-text':
                                            row.gap || row.reset,
                                    }"
                                >
                                    {{ quality(row) }}
                                </p>
                            </td>
                            <td>{{ costs(row) || '—' }}</td>
                            <td>
                                {{
                                    row.coverage === null
                                        ? '—'
                                        : formatPercent(row.coverage)
                                }}
                            </td>
                            <td>
                                {{ row.last ? formatDateTime(row.last) : '—' }}
                            </td>
                        </tr>
                        <tr v-if="!devices.data.length">
                            <td
                                colspan="6"
                                class="text-center text-muted-foreground"
                            >
                                {{ $t('No devices have energy figures.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination :paginator="devices" />
        </section>
        <section v-if="editor" class="grid min-w-0 gap-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-medium">{{ $t('Tariffs') }}</h2>
                <Button
                    v-if="!mode && editor.targets.length"
                    @click="open('add')"
                    >{{ $t('Add tariff') }}</Button
                >
            </div>
            <p class="text-muted-foreground">
                {{
                    $t(
                        'A node tariff overrides its location from the selected date. Prices apply from midnight in the panel time zone.',
                    )
                }}
            </p>
            <form
                v-if="mode"
                class="grid gap-4 rounded-xl border p-4"
                @submit.prevent="submit"
            >
                <h3 class="font-medium">
                    {{
                        mode === 'delete'
                            ? $t('Delete tariff?')
                            : mode === 'edit'
                              ? $t('Edit tariff')
                              : $t('Add tariff')
                    }}
                </h3>
                <p v-if="editing">
                    {{ editing.name }} · {{ editing.valid_from }} ·
                    {{ editing.timezone }}
                </p>
                <div
                    v-if="mode !== 'delete'"
                    class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <label v-if="!editing" class="grid gap-2">
                        {{ $t('Node or location') }}
                        <NativeSelect
                            v-model="form.target"
                            :options="editor.targets"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Valid from') }}
                        <Input v-model="form.valid_from" type="date" required />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Currency (ISO 4217)') }}
                        <Input
                            v-model="form.currency"
                            maxlength="3"
                            pattern="[A-Z]{3}"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Price per kWh') }}
                        <Input
                            v-model="form.price"
                            inputmode="decimal"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('VAT percentage') }}
                        <Input
                            v-model="form.vat"
                            inputmode="decimal"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Billing day') }}
                        <Input
                            v-model="form.billing_day"
                            type="number"
                            min="1"
                            max="28"
                            required
                        />
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="form.inclusive" type="checkbox" />
                        {{ $t('Price includes VAT') }}
                    </label>
                </div>
                <label v-if="confirm" class="flex items-center gap-2">
                    <input v-model="form.confirm" type="checkbox" required />
                    {{ $t('I understand that this changes past costs.') }}
                </label>
                <p v-if="error" class="text-status-danger-text" role="alert">
                    {{ error }}
                </p>
                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="!!pending"
                        @click="close"
                        >{{ $t('Cancel') }}</Button
                    >
                    <Button
                        type="submit"
                        :variant="mode === 'delete' ? 'destructive' : 'default'"
                        :disabled="!!pending || (confirm && !form.confirm)"
                    >
                        <Spinner v-if="busy('tariff')" />
                        {{ mode === 'delete' ? $t('Delete') : $t('Save') }}
                    </Button>
                </div>
            </form>
            <p v-if="!editor.tariffs.data.length" class="text-muted-foreground">
                {{ $t('No tariffs yet.') }}
            </p>
            <article
                v-for="rate in editor.tariffs.data"
                :key="rate.uuid"
                class="flex flex-wrap items-center justify-between gap-3 border-t py-3"
            >
                <div>
                    <p class="font-medium">
                        {{ rate.name }} · {{ rate.valid_from }} ·
                        {{ rate.timezone }}
                    </p>
                    <p class="tabular-nums">
                        {{ decimal(rate.price, 0) }} {{ rate.currency }}/kWh ·
                        {{
                            rate.inclusive
                                ? $t('VAT included')
                                : $t('VAT excluded')
                        }}
                        {{ formatPercent(Number(rate.vat)) }} ·
                        {{ $t('Billing day') }} {{ rate.billing_day }}
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        variant="outline"
                        :disabled="!!mode || !!pending"
                        @click="open('edit', rate)"
                        >{{ $t('Edit') }}</Button
                    >
                    <Button
                        variant="outline"
                        :disabled="!!mode || !!pending"
                        @click="open('delete', rate)"
                        >{{ $t('Delete') }}</Button
                    >
                </div>
            </article>
            <Pagination :paginator="editor.tariffs" />
        </section>
    </div>
</template>
