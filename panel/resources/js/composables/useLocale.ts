import { router, usePage } from '@inertiajs/vue3';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed, readonly, ref } from 'vue';
import { actionErrors } from '@/lib/actionErrors';
import { applyLocale } from '@/lib/i18n';
import { update } from '@/routes/locale';

export function useLocale() {
    const page = usePage();
    const locale = computed(() => page.props.locale);
    const availableLocales = computed(() =>
        readonly(page.props.availableLocales),
    );
    const pending = ref(false);
    const error = ref<string | null>(null);

    function updateLocale(next: string) {
        if (
            pending.value ||
            next === locale.value ||
            !availableLocales.value.includes(next)
        )
            return;
        router.patch(
            update().url,
            { locale: next },
            {
                preserveScroll: true,
                onStart: () => {
                    pending.value = true;
                    error.value = null;
                },
                ...actionErrors((message) => {
                    error.value = message;
                }),
                onSuccess: (response) => {
                    if (!error.value) return applyLocale(response.props.locale);
                },
                onFinish: () => {
                    pending.value = false;
                },
            },
        );
    }

    return {
        locale,
        availableLocales,
        pending: readonly(pending),
        error: readonly(error),
        updateLocale,
        t: trans,
        tc: transChoice,
    };
}
