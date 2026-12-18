import { useHttp } from '@inertiajs/vue3';
import type { ComputedRef, Ref } from 'vue';
import { computed, ref, onScopeDispose } from 'vue';
import { qrCode, recoveryCodes, secretKey } from '@/routes/two-factor';

export type UseTwoFactorAuthReturn = {
    qrCodeSvg: Ref<string | null>;
    manualSetupKey: Ref<string | null>;
    recoveryCodesList: Ref<string[]>;
    errors: Ref<string[]>;
    hasSetupData: ComputedRef<boolean>;
    clearSetupData: () => void;
    clearErrors: () => void;
    clearTwoFactorAuthData: () => void;
    fetchQrCode: () => Promise<void>;
    fetchSetupKey: () => Promise<void>;
    fetchSetupData: () => Promise<void>;
    fetchRecoveryCodes: () => Promise<void>;
};

export const useTwoFactorAuth = (): UseTwoFactorAuthReturn => {
    let setupVersion = 0,
        recoveryVersion = 0,
        disposed = false;
    const qr = useHttp(),
        keyRequest = useHttp(),
        codes = useHttp();
    const errors = ref<string[]>([]);
    const manualSetupKey = ref<string | null>(null);
    const qrCodeSvg = ref<string | null>(null);
    const recoveryCodesList = ref<string[]>([]);

    const hasSetupData = computed<boolean>(
        () => qrCodeSvg.value !== null && manualSetupKey.value !== null,
    );

    const fetchQrCode = async (): Promise<void> => {
        if (disposed) return;
        const version = setupVersion;
        try {
            const { svg } = (await qr.submit(qrCode())) as {
                svg: string;
                url: string;
            };

            if (version === setupVersion) qrCodeSvg.value = svg;
        } catch {
            if (version !== setupVersion) return;
            errors.value.push('Failed to fetch QR code');
            qrCodeSvg.value = null;
        }
    };

    const fetchSetupKey = async (): Promise<void> => {
        if (disposed) return;
        const version = setupVersion;
        try {
            const { secretKey: key } = (await keyRequest.submit(
                secretKey(),
            )) as {
                secretKey: string;
            };

            if (version === setupVersion) manualSetupKey.value = key;
        } catch {
            if (version !== setupVersion) return;
            errors.value.push('Failed to fetch a setup key');
            manualSetupKey.value = null;
        }
    };

    const clearSetupData = (): void => {
        setupVersion++;
        manualSetupKey.value = null;
        qrCodeSvg.value = null;
        clearErrors();
    };

    const clearErrors = (): void => {
        errors.value = [];
    };

    const clearTwoFactorAuthData = (): void => {
        clearSetupData();
        recoveryVersion++;
        recoveryCodesList.value = [];
    };

    const fetchRecoveryCodes = async () => {
        if (disposed) return;
        const version = ++recoveryVersion;
        clearErrors();
        recoveryCodesList.value = [];
        try {
            const result = (await codes.submit(recoveryCodes())) as string[];
            if (version === recoveryVersion) recoveryCodesList.value = result;
        } catch {
            if (version === recoveryVersion)
                errors.value.push('Failed to fetch recovery codes');
        }
    };
    onScopeDispose(() => {
        disposed = true;
        clearTwoFactorAuthData();
    });
    const fetchSetupData = async () => {
        clearSetupData();
        await Promise.all([fetchQrCode(), fetchSetupKey()]);
    };
    return {
        qrCodeSvg,
        manualSetupKey,
        recoveryCodesList,
        errors,
        hasSetupData,
        clearSetupData,
        clearErrors,
        clearTwoFactorAuthData,
        fetchQrCode,
        fetchSetupKey,
        fetchSetupData,
        fetchRecoveryCodes,
    };
};
