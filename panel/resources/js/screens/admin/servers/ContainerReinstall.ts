import { useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { reinstallContainer } from '@/routes/admin/servers';
import type { Option } from '@/types/admin';
export type ContainerReinstallProps = {
    server: string;
    hostname: string;
    templates: Option[];
    disabled: boolean;
};
export function useContainerReinstall(
    props: Readonly<ContainerReinstallProps>,
) {
    const blocked = () => props.disabled;

    const open = ref(false);
    const form = useForm({
        confirm_hostname: '',
        lxc_template: '' as string | null,
    });
    const options = computed(() => [
        { value: '', label: trans('Use the current archive') },
        ...props.templates,
    ]);
    const matches = computed(
        () =>
            form.confirm_hostname.trim().toLowerCase() ===
            props.hostname.toLowerCase(),
    );

    watch(
        [() => props.server, () => props.hostname, () => props.disabled],
        () => {
            open.value = false;
            form.reset();
            form.clearErrors();
        },
        { flush: 'sync' },
    );
    function openDialog() {
        form.reset();
        form.clearErrors();
        open.value = true;
    }

    function submit() {
        if (
            open.value &&
            !blocked() &&
            !form.processing &&
            matches.value &&
            (form.lxc_template === '' ||
                props.templates.some((t) => t.value === form.lxc_template))
        ) {
            form.submit(reinstallContainer(props.server), {
                preserveScroll: true,
                onSuccess: () => (open.value = false),
            });
        }
    }

    return { open, form, options, matches, openDialog, submit };
}
