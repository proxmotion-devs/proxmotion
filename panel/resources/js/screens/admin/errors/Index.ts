import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import {
    errorReplacements,
    errorSourceLabels,
    errorState,
    severityLabels,
    severityTones,
    type ErrorRow,
    type ErrorSeverity,
} from '@/lib/errors';
import { index } from '@/routes/admin/errors';
import type { Paginated } from '@/types/admin';

export type { ErrorRow } from '@/lib/errors';
export type ErrorState = 'open' | 'resolved' | 'recovered' | 'all';
export type ErrorFilters = {
    state: ErrorState;
    severity: ErrorSeverity | null;
    source: string | null;
    code: string | null;
    subject: string | null;
    q: string | null;
};
export type Props = {
    errors: Paginated<ErrorRow>;
    filters: ErrorFilters;
    states: ErrorState[];
    severities: ErrorSeverity[];
    sources: string[];
    codes: string[];
    canResolve: boolean;
};

const stateLabels: Record<ErrorState, string> = {
    open: 'Unresolved',
    resolved: 'Resolved for me',
    recovered: 'Recovered',
    all: 'All errors',
};

/** The error center's list (docs/adr/0073 §5). */
export function useErrorCenter(props: Props) {
    const initial = (): Record<keyof ErrorFilters, string> => ({
        state: props.filters.state,
        severity: props.filters.severity ?? '',
        source: props.filters.source ?? '',
        code: props.filters.code ?? '',
        subject: props.filters.subject ?? '',
        q: props.filters.q ?? '',
    });
    const form = reactive(initial());

    function apply() {
        const query = Object.fromEntries(
            Object.entries(form).filter(
                ([key, value]) =>
                    value !== '' && !(key === 'state' && value === 'open'),
            ),
        );
        router.visit(index({ query }), {
            preserveScroll: true,
            preserveState: true,
        });
    }
    function reset() {
        Object.assign(form, {
            state: 'open',
            severity: '',
            source: '',
            code: '',
            subject: '',
            q: '',
        });
        apply();
    }

    const filtered = computed(() =>
        Object.entries(props.filters).some(([key, value]) =>
            key === 'state' ? value !== 'open' : value !== null,
        ),
    );

    return {
        form,
        apply,
        reset,
        filtered,
        stateLabels,
        severityLabels,
        severityTones,
        sourceLabels: errorSourceLabels,
        replacements: errorReplacements,
        state: errorState,
    };
}
