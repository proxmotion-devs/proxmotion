import { router } from '@inertiajs/vue3';

type FilterForm = Record<string, string | number>;

export function buildFilterQuery(form: FilterForm): Record<string, string> {
    return Object.fromEntries(
        Object.entries(form)
            .map(([key, value]) => [key, String(value).trim()])
            .filter(
                ([key, value]) =>
                    value !== '' && !(key === 'state' && value === 'all'),
            ),
    );
}

export function visitFilteredIndex(
    index: (options: {
        query: Record<string, string>;
    }) => Parameters<typeof router.visit>[0],
    form: FilterForm,
) {
    router.visit(index({ query: buildFilterQuery(form) }), {
        preserveScroll: true,
        preserveState: true,
    });
}
