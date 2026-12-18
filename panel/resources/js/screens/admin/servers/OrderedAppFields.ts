import { trans } from 'laravel-vue-i18n';
import { type Ref, computed, watch } from 'vue';
import type { AppInput, OrderedAppOption } from '@/types/admin';
export type OrderedAppFieldsProps = {
    options: OrderedAppOption[];
    osTemplate: string | null;
    errors: Record<string, string>;
};
export function useOrderedApp(
    props: Readonly<OrderedAppFieldsProps>,
    app: Ref<string>,
    inputs: Ref<Record<string, string | number | boolean>>,
) {
    const available = computed(() =>
        props.options.filter(
            (option) =>
                props.osTemplate !== null &&
                option.os_templates.includes(props.osTemplate),
        ),
    );

    const selectOptions = computed(() => [
        { value: '', label: trans('No app') },
        ...available.value.map((option) => ({
            value: option.slug,
            label: option.name,
        })),
    ]);

    const selected = computed(() =>
        available.value.find((option) => option.slug === app.value),
    );

    const defaults = (declared: AppInput[]) =>
        Object.fromEntries(
            declared
                .filter((input) => input.default !== null)
                .map((input) => [
                    input.key,
                    input.default as string | number | boolean,
                ]),
        );

    watch(app, () => {
        inputs.value = defaults(selected.value?.inputs ?? []);
    });

    // Another OS template may not suit the chosen app.
    watch(
        () => props.osTemplate,
        () => {
            if (app.value !== '' && selected.value === undefined) {
                app.value = '';
            }
        },
    );

    return { selectOptions, selected };
}
