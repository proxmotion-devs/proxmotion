import { trans } from 'laravel-vue-i18n';
import type { FlashToast } from '@/types/ui';

// Laravel supplies localized messages. Transport failures may contain HTML
// or internal details, so only show a translated fallback for those.
export function actionErrors(report: (message: string) => void) {
    const fallback = () => report(trans('Something went wrong.'));
    return {
        onFlash(flash: Record<string, unknown>) {
            const toast = flash.toast as FlashToast | undefined;
            if (toast?.type === 'error') {
                if (toast.message) report(toast.message);
                else fallback();
            }
        },
        onError(errors: Record<string, unknown>) {
            for (const value of Object.values(errors)) {
                const message = (Array.isArray(value) ? value : [value]).find(
                    (item) => typeof item === 'string' && item.trim() !== '',
                );
                if (message) {
                    report(message);
                    return;
                }
            }
            fallback();
        },
        onNetworkError: fallback,
        onHttpException: fallback,
    };
}
