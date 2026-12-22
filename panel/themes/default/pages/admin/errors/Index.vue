<script setup lang="ts">
import { Head, InfiniteScroll, Link } from '@inertiajs/vue3';
import { Filter, X } from '@lucide/vue';
import GuideBox from '@/components/admin/GuideBox.vue';
import NativeSelect from '@/components/admin/NativeSelect.vue';
import Pagination from '@/components/admin/Pagination.vue';
import StatusBadge from '@/components/admin/StatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    screenLinks,
    useErrorCenter,
    useFormatters,
    type ErrorCenterProps as Props,
} from '@proxmotion/theme-sdk';

/** The error center (docs/adr/0073): everything that failed, in one list. */
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Errors', href: screenLinks.errors() }],
    },
});
const props = defineProps<Props>();
const {
    form,
    apply,
    reset,
    filtered,
    pastKey,
    end,
    severityLabels,
    severityTones,
    sourceLabels,
    replacements,
    state,
} = useErrorCenter(props);
const { formatDateTime } = useFormatters();
</script>

<template>
    <Head title="Errors" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Errors"
            description="Everything that failed in the panel and on your servers, with what it means and how to fix it."
        />
        <GuideBox id="errors" title="How the error list works">
            {{
                $t(
                    'The same error is listed once and counted. Open it to see the cause and the steps to fix it. It moves to the past problems by itself once the same operation succeeds or a check passes; page and job errors, which nothing reports a success of, after 36 hours without a repeat. Resolving hides it for you only. If it happens again, it is back in the list.',
                )
            }}
        </GuideBox>

        <form
            class="grid gap-3 rounded-xl border p-4 sm:grid-cols-2 lg:grid-cols-4"
            data-test="error-filters"
            @submit.prevent="apply"
        >
            <div class="flex flex-col gap-1.5 sm:col-span-2">
                <Label for="error-q">{{ $t('Search') }}</Label>
                <Input
                    id="error-q"
                    v-model="form.q"
                    :placeholder="$t('Code, record, message or reference')"
                    maxlength="100"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="error-severity">{{ $t('Severity') }}</Label>
                <NativeSelect
                    id="error-severity"
                    v-model="form.severity"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...severities.map((value) => ({
                            value,
                            label: $t(severityLabels[value]),
                        })),
                    ]"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="error-source">{{ $t('Source') }}</Label>
                <NativeSelect
                    id="error-source"
                    v-model="form.source"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...sources.map((value) => ({
                            value,
                            label: $t(sourceLabels[value] ?? value),
                        })),
                    ]"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <Label for="error-code">{{ $t('Error code') }}</Label>
                <NativeSelect
                    id="error-code"
                    v-model="form.code"
                    :options="[
                        { value: '', label: $t('Any') },
                        ...codes.map((value) => ({ value, label: value })),
                    ]"
                />
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <Button type="submit">
                    <Filter class="size-4" aria-hidden="true" />
                    {{ $t('Filter') }}
                </Button>
                <Button
                    v-if="filtered"
                    type="button"
                    variant="ghost"
                    @click="reset"
                >
                    <X class="size-4" aria-hidden="true" />
                    {{ $t('Clear') }}
                </Button>
            </div>
        </form>

        <div v-if="errors.total > 0" class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Severity') }}
                        </th>
                        <th class="px-3 py-2 font-medium">{{ $t('Error') }}</th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Record') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Occurrences') }}
                        </th>
                        <th class="px-3 py-2 font-medium">
                            {{ $t('Last seen') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="error in errors.data"
                        :key="error.uuid"
                        class="border-t align-top"
                        data-test="error-row"
                    >
                        <td class="px-3 py-2">
                            <StatusBadge
                                :tone="severityTones[error.severity]"
                                :label="severityLabels[error.severity]"
                            />
                        </td>
                        <td class="max-w-xl px-3 py-2">
                            <Link
                                :href="screenLinks.showError(error.uuid)"
                                class="font-medium underline-offset-2 hover:underline"
                            >
                                {{
                                    $t(
                                        error.title,
                                        replacements(error.parameters),
                                    )
                                }}
                            </Link>
                            <span
                                v-if="error.summary"
                                class="mt-0.5 line-clamp-2 text-xs break-words text-muted-foreground"
                                >{{ error.summary }}</span
                            >
                            <span class="mt-0.5 block text-xs">
                                <code>{{ error.code }}</code>&nbsp;·&nbsp;
                                {{
                                    $t(
                                        sourceLabels[error.source] ??
                                            error.source,
                                    )
                                }}
                            </span>
                        </td>
                        <td class="min-w-44 px-3 py-2 wrap-anywhere">
                            {{ error.subject.label ?? '—' }}
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            {{ error.occurrences }}
                            <span
                                v-if="error.lasting"
                                class="block text-xs text-muted-foreground"
                                >{{ error.lasting }}</span
                            >
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            {{ formatDateTime(error.last_seen_at) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p
            v-else
            class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
        >
            {{
                filtered
                    ? $t('No errors match these filters.')
                    : $t('No open errors.')
            }}
        </p>

        <Pagination :paginator="errors" />

        <section class="flex flex-col gap-3" data-test="past-errors">
            <div>
                <h2 class="font-medium">{{ $t('Past problems') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        $t(
                            'What is over, with when and how that was confirmed, and what you resolved for yourself.',
                        )
                    }}
                </p>
            </div>
            <p
                v-if="past.data.length === 0"
                class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                {{
                    filtered
                        ? $t('No past problems match these filters.')
                        : $t('No past problems.')
                }}
            </p>
            <InfiniteScroll
                v-else
                :key="pastKey"
                data="past"
                only-next
                preserve-url
                :buffer="200"
                class="flex flex-col gap-2"
            >
                <article
                    v-for="error in past.data"
                    :key="error.uuid"
                    class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-3 text-sm"
                    data-test="past-error-row"
                >
                    <div class="min-w-0 flex-1">
                        <Link
                            :href="screenLinks.showError(error.uuid)"
                            class="font-medium underline-offset-2 hover:underline"
                        >
                            {{
                                $t(error.title, replacements(error.parameters))
                            }}
                        </Link>
                        <p class="text-xs break-words text-muted-foreground">
                            {{ $t(severityLabels[error.severity]) }} ·
                            {{ $t(sourceLabels[error.source] ?? error.source) }}
                            <template v-if="error.subject.label">
                                · {{ error.subject.label }}
                            </template>
                            · ×{{ error.occurrences }}
                        </p>
                        <p
                            v-if="error.recovered_at"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            {{ $t(end(error.recovered_by).text) }}
                        </p>
                    </div>
                    <div class="flex flex-col items-end gap-1 text-xs">
                        <StatusBadge
                            :tone="state(error).tone"
                            :label="state(error).label"
                        />
                        <span class="whitespace-nowrap">{{
                            formatDateTime(
                                error.recovered_at ?? error.last_seen_at,
                            )
                        }}</span>
                        <span v-if="error.lasted" class="text-muted-foreground">
                            {{
                                $t('Lasted :duration', {
                                    duration: error.lasted,
                                })
                            }}
                        </span>
                    </div>
                </article>
                <template #loading>
                    <p class="flex justify-center p-3">
                        <Spinner />
                    </p>
                </template>
            </InfiniteScroll>
        </section>
    </div>
</template>
