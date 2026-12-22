<script setup lang="ts">
import { Head, InfiniteScroll, Link } from '@inertiajs/vue3';
import Pagination from '../../../components/admin/Pagination.vue';
import StatusBadge from '../../../components/admin/StatusBadge.vue';
import {
    screenLinks,
    useErrorCenter,
    useFormatters,
    type ErrorCenterProps,
} from '@proxmotion/theme-sdk';
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Errors', href: screenLinks.errors() }],
    },
});
const props = defineProps<ErrorCenterProps>();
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
    <section>
        <h1>{{ $t('Errors') }}</h1>
        <form @submit.prevent="apply">
            <input v-model="form.q" :aria-label="$t('Search')" />
            <select v-model="form.severity" :aria-label="$t('Severity')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in severities" :key="value" :value="value">
                    {{ $t(severityLabels[value]) }}
                </option>
            </select>
            <select v-model="form.source" :aria-label="$t('Source')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in sources" :key="value" :value="value">
                    {{ $t(sourceLabels[value] ?? value) }}
                </option>
            </select>
            <select v-model="form.code" :aria-label="$t('Error code')">
                <option value="">{{ $t('Any') }}</option>
                <option v-for="value in codes" :key="value" :value="value">
                    {{ value }}
                </option>
            </select>
            <button type="submit">{{ $t('Filter') }}</button>
            <button type="button" @click="reset">{{ $t('Clear') }}</button>
        </form>
        <article
            v-for="error in errors.data"
            :key="error.uuid"
            class="border-b py-3"
            data-test="error-row"
        >
            <StatusBadge
                :tone="severityTones[error.severity]"
                :label="severityLabels[error.severity]"
            />
            <h2>
                <Link
                    :href="screenLinks.showError(error.uuid)"
                    class="underline"
                    >{{ $t(error.title, replacements(error.parameters)) }}</Link
                >
            </h2>
            <p v-if="error.summary" class="break-words">{{ error.summary }}</p>
            <p class="text-xs text-muted-foreground">
                {{ error.code }} · {{ error.subject.label ?? '—' }} ·
                {{ formatDateTime(error.last_seen_at) }} · ×{{
                    error.occurrences
                }}<template v-if="error.lasting">
                    · {{ error.lasting }}</template
                >
            </p>
        </article>
        <p v-if="errors.total === 0">
            {{
                filtered
                    ? $t('No errors match these filters.')
                    : $t('No open errors.')
            }}
        </p>
        <Pagination :paginator="errors" />
        <h2>{{ $t('Past problems') }}</h2>
        <p v-if="past.data.length === 0">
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
        >
            <article
                v-for="error in past.data"
                :key="error.uuid"
                class="border-b py-3"
                data-test="past-error-row"
            >
                <StatusBadge
                    :tone="state(error).tone"
                    :label="state(error).label"
                />
                <h3>
                    <Link
                        :href="screenLinks.showError(error.uuid)"
                        class="underline"
                        >{{
                            $t(error.title, replacements(error.parameters))
                        }}</Link
                    >
                </h3>
                <p v-if="error.recovered_at">
                    {{ $t(end(error.recovered_by).text) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ error.subject.label ?? '—' }} ·
                    {{
                        formatDateTime(error.recovered_at ?? error.last_seen_at)
                    }}
                    · ×{{ error.occurrences
                    }}<template v-if="error.lasted">
                        ·
                        {{
                            $t('Lasted :duration', { duration: error.lasted })
                        }}</template
                    >
                </p>
            </article>
        </InfiniteScroll>
    </section>
</template>
