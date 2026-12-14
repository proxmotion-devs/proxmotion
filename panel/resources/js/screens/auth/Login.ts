import { store } from '@/routes/login';
import { request } from '@/routes/password';

export const login = store.form;
export const resetPassword = request;

export type Props = {
    status?: string;
    canResetPassword: boolean;
};
