import { usePage, useForm } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { update } from '@/routes/profile';
import { send } from '@/routes/verification';

export function useProfile() {
    const page = usePage();
    const user = page.props.auth.user;
    const draft = useForm({ name: user.name, email: user.email });
    const form = reactive({
        get name() {
            return draft.name;
        },
        set name(value: string) {
            draft.name = value;
        },
        get email() {
            return draft.email;
        },
        set email(value: string) {
            draft.email = value;
        },
        get processing() {
            return draft.processing;
        },
        get errors() {
            return draft.errors;
        },
        get saved() {
            return draft.recentlySuccessful;
        },
    });
    const verification = computed(() =>
        page.props.mustVerifyEmail && !page.props.auth.user.email_verified_at
            ? send()
            : null,
    );
    const sent = computed(() => page.props.status === 'verification-link-sent');
    function submit() {
        if (!draft.processing) draft.submit(update(), { preserveScroll: true });
    }
    return { form, submit, verification, sent };
}
