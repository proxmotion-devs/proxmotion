import { router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, reactive, readonly, ref, toRef } from 'vue';
import { hostnameExample } from '@/lib/hostnames';
import { useUnsavedChanges } from '@/lib/unsavedChanges';
import { store, update } from '@/routes/admin/locations';
import type { Location } from '@/types/admin';
import type { ThemeForm } from '@/types/theme';
import type { FlashToast } from '@/types/ui';

export type Props = { locations: Location[] };

function fields(location: Location | null) {
    return {
        name: location?.name ?? '',
        code: location?.code ?? '',
        country_code: location?.country_code ?? '',
        description: location?.description ?? '',
        hostname_template: location?.hostname_template ?? '',
        protected_networks: location?.protected_networks.join('\n') ?? '',
    };
}

export type LocationValues = ReturnType<typeof fields>;

export function useLocationEditor() {
    const open = ref(false);
    const editing = ref<Location | null>(null);
    const discardOpen = ref(false);
    let requested: Location | null | undefined;
    const data = useForm(fields(null));
    const values = reactive({
        name: toRef(data, 'name'),
        code: toRef(data, 'code'),
        country_code: toRef(data, 'country_code'),
        description: toRef(data, 'description'),
        hostname_template: toRef(data, 'hostname_template'),
        protected_networks: toRef(data, 'protected_networks'),
    });
    const summary = ref<string | null>(null);
    const failure = ref(0);
    const uncertainTargets = reactive(new Set<string>());
    const targetKey = computed(() => editing.value?.uuid ?? 'create');
    const needsRefresh = computed(() => uncertainTargets.has(targetKey.value));
    const refreshMessage = () =>
        trans(
            'The save could not be confirmed. Refresh locations before trying again.',
        );
    const templateExample = computed(() =>
        values.hostname_template.trim() === ''
            ? ''
            : hostnameExample(values.hostname_template, values.code),
    );
    const isDirty = computed(() => data.isDirty);
    useUnsavedChanges(() => open.value && isDirty.value);
    let generation = 0;
    onBeforeUnmount(() => {
        generation++;
    });

    function reset() {
        if (data.processing) return;
        data.reset();
        data.clearErrors();
        summary.value = needsRefresh.value ? refreshMessage() : null;
    }
    function begin(location?: Location | null) {
        generation++;
        data.processing = false;
        editing.value = location ?? null;
        data.defaults(fields(editing.value));
        reset();
        open.value = location !== undefined;
        discardOpen.value = false;
        requested = undefined;
    }
    function request(location?: Location | null) {
        if (data.processing) return;
        if (
            open.value &&
            location !== undefined &&
            location?.uuid === editing.value?.uuid
        )
            return;
        if (open.value && isDirty.value) {
            requested = location;
            discardOpen.value = true;
        } else begin(location);
    }
    const dialogOpen = computed({
        get: () => open.value,
        set: (value: boolean) => {
            if (!value) request();
        },
    });
    function discard() {
        if (discardOpen.value) begin(requested);
    }

    function report(message: string | null) {
        summary.value = message;
        failure.value++;
    }
    function uncertain() {
        uncertainTargets.add(targetKey.value);
        report(refreshMessage());
        return false;
    }

    // Use the form's whitelisted data, but manage the visit here. Inertia's
    // form.submit updates defaults on every redirect, including error toasts.
    function submit() {
        if (
            !open.value ||
            data.processing ||
            needsRefresh.value ||
            discardOpen.value
        )
            return;
        const id = ++generation;
        const action = editing.value ? update(editing.value.uuid) : store();
        const payload = data.data();
        let toast: FlashToast | undefined;
        const failed = () => (id === generation ? uncertain() : false);
        router.visit(action, {
            data: payload,
            preserveScroll: true,
            preserveState: true,
            onStart() {
                if (id !== generation) return;
                data.processing = true;
                data.clearErrors();
                summary.value = null;
            },
            onFlash(flash) {
                toast = flash.toast as FlashToast | undefined;
            },
            onSuccess(page) {
                if (id !== generation) return;
                const result =
                    toast ?? (page.flash?.toast as FlashToast | undefined);
                if (result?.type === 'success') begin();
                else if (result?.type === 'error')
                    report(result.message || trans('Something went wrong.'));
                else uncertain();
            },
            onError(errors) {
                if (id !== generation) return;
                const messages = Object.fromEntries(
                    Object.entries(errors).map(([key, value]) => [
                        key,
                        Array.isArray(value) ? value.join(' ') : value,
                    ]),
                );
                data.setError(messages);
                const unmatched = Object.entries(messages).filter(
                    ([key]) =>
                        !Object.hasOwn(values, key) &&
                        !key.startsWith('protected_networks.'),
                );
                report(
                    unmatched.map(([, message]) => message).join(' ') || null,
                );
            },
            onNetworkError: failed,
            onHttpException: failed,
            onCancel() {
                if (id === generation && data.processing) uncertain();
            },
            onFinish() {
                if (id === generation) {
                    generation++;
                    data.processing = false;
                }
            },
        });
    }

    function refresh() {
        if (!needsRefresh.value || data.processing) return;
        const id = ++generation;
        router.reload({
            only: ['locations'],
            onNetworkError: () => (id === generation ? uncertain() : false),
            onHttpException: () => (id === generation ? uncertain() : false),
            onStart() {
                if (id === generation) data.processing = true;
            },
            onSuccess(page) {
                if (id !== generation) return;
                const locations = page.props.locations as
                    | Location[]
                    | undefined;
                if (
                    !Array.isArray(locations) ||
                    (page.flash?.toast as FlashToast | undefined)?.type ===
                        'error'
                ) {
                    uncertain();
                    return;
                }
                uncertainTargets.delete(targetKey.value);
                summary.value = null;
                if (editing.value) {
                    const target = locations.find(
                        (item) => item.uuid === editing.value?.uuid,
                    );
                    if (!target) {
                        begin();
                        return;
                    }
                    editing.value = target;
                    data.defaults(fields(target));
                }
            },
            onFinish() {
                if (id === generation) {
                    generation++;
                    data.processing = false;
                }
            },
        });
    }
    const form: ThemeForm<LocationValues> = {
        values,
        isDirty,
        processing: computed(() => data.processing),
        errors: computed(() => readonly(data.errors)),
        error: readonly(summary),
        submit,
        reset,
    };
    return {
        dialogOpen,
        editing: readonly(editing),
        form,
        templateExample,
        openForm: (location: Location | null) => request(location),
        discardOpen,
        discard,
        failure: readonly(failure),
        needsRefresh: readonly(needsRefresh),
        refresh,
    };
}
export type LocationEditor = ReturnType<typeof useLocationEditor>;
