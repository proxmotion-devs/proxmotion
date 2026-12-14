import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { store } from '@/routes/admin/users';

export type Props = {
    users: {
        uuid: string;
        name: string;
        email: string;
        two_factor: boolean;
    }[];
};

export function useIndex() {
    const dialogOpen = ref(false);
    const form = useForm({ name: '', email: '', password: '' });

    const openForm = () => {
        form.reset();
        form.clearErrors();
        dialogOpen.value = true;
    };

    const submit = () => {
        form.submit(store(), {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return { dialogOpen, form, openForm, submit };
}
