import type { Passkey } from '@/types/auth';

export type ManagePasskeysProps = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

export type ManageTwoFactorProps = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    /** Required by the panel and not set up yet (EnsureTwoFactorIsEnabled). */
    twoFactorRequired?: boolean;
};

// oxfmt-ignore
export type Props = {
    passwordRules: string;
} & ManagePasskeysProps &
    ManageTwoFactorProps;
