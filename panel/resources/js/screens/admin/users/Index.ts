import { useForm } from '@inertiajs/vue3';
import { ref, watch, onScopeDispose } from 'vue';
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

    const forgetPassword = () => {
        form.password = '';
    };
    watch(
        dialogOpen,
        (open) => {
            if (!open) forgetPassword();
        },
        { flush: 'sync' },
    );
    onScopeDispose(forgetPassword);
    const openForm = () => {
        if (form.processing || dialogOpen.value) return;
        form.reset();
        form.clearErrors();
        dialogOpen.value = true;
    };

    const submit = () => {
        if (!dialogOpen.value || form.processing) return;
        form.submit(store(), {
            preserveScroll: true,
            onSuccess: () => (dialogOpen.value = false),
        });
    };
    return { dialogOpen, form, openForm, submit };
}
