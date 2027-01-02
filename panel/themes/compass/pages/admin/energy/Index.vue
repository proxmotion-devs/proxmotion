<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    screenLinks,
    useEnergy,
    useFormatters,
    type EnergyProps,
} from '@proxmotion/theme-sdk';
import GuideBox from '../../../components/admin/GuideBox.vue';
import Pagination from '../../../components/admin/Pagination.vue';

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
    <section
        data-compass="energy/Index"
        class="compass-panel grid min-w-0 gap-4"
    >
        <h1>{{ $t('Energy') }}</h1>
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
                <select v-model="range.period">
                    <option
                        v-for="choice in periods"
                        :key="choice.value"
                        :value="choice.value"
                    >
                        {{ choice.label }}
                    </option>
                </select>
            </label>
            <template v-if="range.period === 'custom'">
                <label class="grid gap-2">
                    {{ $t('From') }}
                    <input
                        v-model="range.from"
                        type="date"
                        :max="today"
                        required
                    />
                </label>
                <label class="grid gap-2">
                    {{ $t('To') }}
                    <input
                        v-model="range.to"
                        type="date"
                        :min="range.from"
                        :max="today"
                        required
                    />
                </label>
            </template>
            <button type="submit" :disabled="!!pending">
                <span v-if="busy('period')" role="status">…</span>
                {{ $t('Apply') }}
            </button>
            <span class="py-2 text-muted-foreground">{{ timezone }}</span>
        </form>
        <p v-if="error && !mode" class="text-status-danger-text" role="alert">
            {{ error }}
        </p>
        <article class="grid gap-2 tabular-nums">
            <h2>{{ $t('Consumption') }} · {{ decimal(summary.kwh) }} kWh</h2>
            <p>{{ quality(summary) }}</p>
            <p>
                {{ $t('Coverage') }}
                {{
                    summary.coverage === null
                        ? '—'
                        : formatPercent(summary.coverage)
                }}
            </p>
            <p v-if="summary.projection !== null">
                {{ $t('Projected month') }}
                {{ decimal(summary.projection) }} kWh
            </p>
            <p>
                {{ $t('Last reading') }}
                {{ summary.last ? formatDateTime(summary.last) : '—' }}
            </p>
            <p v-for="amount in summary.amounts" :key="amount.currency ?? '-'">
                {{ amount.currency ?? $t('No tariff') }} ·
                {{ decimal(amount.kwh) }} kWh
                <template v-if="amount.currency">
                    · {{ $t('Net') }} {{ decimal(amount.net) }} ·
                    {{ $t('VAT') }} {{ decimal(amount.vat) }} ·
                    {{ $t('Gross') }} {{ decimal(amount.gross) }}
                </template>
            </p>
            <p v-if="!summary.amounts.length">
                {{ $t('No covered intervals in this period.') }}
            </p>
        </article>
        <figure v-if="bars.length">
            <figcaption>{{ $t('Daily consumption (kWh)') }}</figcaption>
            <p
                v-if="bars.length === 1"
                data-test="single-day"
                class="tabular-nums"
            >
                {{ bars[0].text }}
            </p>
            <div
                v-else
                class="max-h-96 space-y-3 overflow-y-auto pr-2"
                data-test="daily-chart"
            >
                <div
                    v-for="bar in bars"
                    :key="bar.date"
                    class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 sm:grid-cols-[7rem_minmax(0,1fr)_8rem]"
                >
                    <span class="text-xs text-muted-foreground tabular-nums">{{
                        bar.date
                    }}</span>
                    <div
                        class="col-span-2 row-start-2 h-3 overflow-hidden rounded bg-muted sm:col-span-1 sm:row-start-auto"
                        role="img"
                        :aria-label="bar.text"
                    >
                        <div
                            v-if="bar.kwh !== null"
                            class="h-full rounded bg-primary/80"
                            :style="{ width: bar.height + '%' }"
                        />
                    </div>
                    <span
                        class="col-start-2 row-start-1 text-right text-sm tabular-nums sm:col-start-auto sm:row-start-auto"
                        >{{
                            bar.kwh === null
                                ? $t('No data')
                                : decimal(bar.kwh) + ' kWh'
                        }}</span
                    >
                </div>
            </div>
        </figure>
        <h2>{{ $t('Devices') }}</h2>
        <p v-if="!devices.data.length">
            {{ $t('No devices have energy figures.') }}
        </p>
        <article
            v-for="row in devices.data"
            :key="row.uuid"
            class="grid gap-2 border-t py-3"
        >
            <h3>
                {{ row.device }} · {{ row.node ?? '—' }} ·
                {{ row.location ?? '—' }}
            </h3>
            <p>{{ $t('Energy source') }} · {{ row.figure ?? '—' }}</p>
            <p v-if="filters.period === 'cycle'">
                {{ $t('From') }} {{ row.from }}
            </p>
            <p>{{ decimal(row.kwh) }} kWh · {{ quality(row) }}</p>
            <p>{{ $t('Gross') }} {{ costs(row) || '—' }}</p>
            <p>
                {{ $t('Coverage') }}
                {{ row.coverage === null ? '—' : formatPercent(row.coverage) }}
            </p>
            <p>
                {{ $t('Last reading') }}
                {{ row.last ? formatDateTime(row.last) : '—' }}
            </p>
            <form
                v-if="editor"
                class="flex flex-wrap gap-2"
                @submit.prevent="saveSource(row)"
            >
                <select
                    v-model="selected[row.uuid]"
                    :aria-label="
                        $t('Energy source for :name', { name: row.device })
                    "
                >
                    <option
                        v-for="choice in choices(row)"
                        :key="choice.value"
                        :value="choice.value"
                    >
                        {{ choice.label }}
                    </option>
                </select>
                <button
                    type="submit"
                    :disabled="!!pending || selected[row.uuid] === row.source"
                >
                    {{ busy(row.uuid) ? $t('Saving…') : $t('Save') }}
                </button>
            </form>
        </article>
        <Pagination :paginator="devices" />
        <section v-if="editor" class="grid min-w-0 gap-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-medium">{{ $t('Tariffs') }}</h2>
                <button
                    v-if="!mode && editor.targets.length"
                    @click="open('add')"
                >
                    {{ $t('Add tariff') }}
                </button>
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
                        <select v-model="form.target" required>
                            <option
                                v-for="choice in editor.targets"
                                :key="choice.value"
                                :value="choice.value"
                            >
                                {{ choice.label }}
                            </option>
                        </select>
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Valid from') }}
                        <input v-model="form.valid_from" type="date" required />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Currency (ISO 4217)') }}
                        <input
                            v-model="form.currency"
                            maxlength="3"
                            pattern="[A-Z]{3}"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Price per kWh') }}
                        <input
                            v-model="form.price"
                            inputmode="decimal"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('VAT percentage') }}
                        <input
                            v-model="form.vat"
                            inputmode="decimal"
                            required
                        />
                    </label>
                    <label class="grid gap-2">
                        {{ $t('Billing day') }}
                        <input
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
                    <button type="button" :disabled="!!pending" @click="close">
                        {{ $t('Cancel') }}
                    </button>
                    <button
                        type="submit"
                        :class="{
                            'text-status-danger-text': mode === 'delete',
                        }"
                        :disabled="!!pending || (confirm && !form.confirm)"
                    >
                        <span v-if="busy('tariff')" role="status">…</span>
                        {{ mode === 'delete' ? $t('Delete') : $t('Save') }}
                    </button>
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
                    <button
                        :disabled="!!mode || !!pending"
                        @click="open('edit', rate)"
                    >
                        {{ $t('Edit') }}
                    </button>
                    <button
                        :disabled="!!mode || !!pending"
                        @click="open('delete', rate)"
                    >
                        {{ $t('Delete') }}
                    </button>
                </div>
            </article>
            <Pagination :paginator="editor.tariffs" />
        </section>
    </section>
</template>
