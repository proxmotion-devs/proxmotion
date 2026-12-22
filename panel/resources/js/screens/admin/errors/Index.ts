import { router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import {
    errorEnd,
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
export type ErrorFilters = {
    severity: ErrorSeverity | null;
    source: string | null;
    code: string | null;
    subject: string | null;
    q: string | null;
};
export type Props = {
    /** Still there and not resolved by this administrator. */
    errors: Paginated<ErrorRow>;
    /** Over or resolved by this administrator; more load while scrolling. */
    past: { data: ErrorRow[] };
    filters: ErrorFilters;
    severities: ErrorSeverity[];
    sources: string[];
    codes: string[];
    canResolve: boolean;
};

/** The error center's list (docs/adr/0073 §5). */
export function useErrorCenter(props: Props) {
    const initial = (): Record<keyof ErrorFilters, string> => ({
        severity: props.filters.severity ?? '',
        source: props.filters.source ?? '',
        code: props.filters.code ?? '',
        subject: props.filters.subject ?? '',
        q: props.filters.q ?? '',
    });
    const form = reactive(initial());
    const applied = ref(0);

    function apply() {
        const query = Object.fromEntries(
            Object.entries(form).filter(([, value]) => value !== ''),
        );
        router.visit(index({ query }), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                applied.value++;
            },
        });
    }
    function reset() {
        Object.assign(form, {
            severity: '',
            source: '',
            code: '',
            subject: '',
            q: '',
        });
        apply();
    }

    const filtered = computed(() =>
        Object.values(props.filters).some((value) => value !== null),
    );

    return {
        form,
        apply,
        reset,
        filtered,
        /**
         * Key of the past problems: filtering, also with the same filters,
         * starts their list again at its first page.
         */
        pastKey: computed(
            () => `${applied.value}:${JSON.stringify(props.filters)}`,
        ),
        end: errorEnd,
        severityLabels,
        severityTones,
        sourceLabels: errorSourceLabels,
        replacements: errorReplacements,
        state: errorState,
    };
}
