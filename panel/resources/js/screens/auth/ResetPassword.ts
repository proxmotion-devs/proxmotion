import { ref } from 'vue';

export type Props = {
    token: string;
    email: string;
    passwordRules: string;
};

export function useResetPassword(props: Readonly<Props>) {
    const inputEmail = ref(props.email);
    return { inputEmail };
}
