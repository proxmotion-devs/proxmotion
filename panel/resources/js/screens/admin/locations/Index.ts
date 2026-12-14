import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { hostnameExample } from '@/lib/hostnames';
import { store, update } from '@/routes/admin/locations';
import type { Location } from '@/types/admin';

export type Props = { locations: Location[] };

export function useIndex() {
    const dialogOpen = ref(false);
    const editing = ref<Location | null>(null);

    const form = useForm({
        name: '',
        code: '',
        country_code: '',
        description: '',
        hostname_template: '',
        protected_networks: '',
    });

    const templateExample = computed(() =>
        form.hostname_template.trim() === ''
            ? ''
            : hostnameExample(form.hostname_template, form.code),
    );

    const openForm = (location: Location | null) => {
        editing.value = location;
        form.clearErrors();
        form.defaults({
            name: location?.name ?? '',
            code: location?.code ?? '',
            country_code: location?.country_code ?? '',
            description: location?.description ?? '',
            hostname_template: location?.hostname_template ?? '',
            protected_networks: location?.protected_networks.join('\n') ?? '',
        });
        form.reset();
        dialogOpen.value = true;
    };

    const submit = () => {
        const action = editing.value ? update(editing.value.uuid) : store();

        form.submit(action, {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return { dialogOpen, editing, form, templateExample, openForm, submit };
}
