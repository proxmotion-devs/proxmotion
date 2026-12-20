import { describe, expect, it, vi } from 'vite-plus/test';
import { initializePageLocale } from '@/lib/pageLocale';

type Navigate = (event: {
    detail: { page: { props: Record<string, unknown> } };
}) => void;

const { handlers, loadLanguage } = vi.hoisted(() => ({
    handlers: {} as Record<string, Navigate>,
    loadLanguage: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: (event: string, handler: Navigate) => (handlers[event] = handler),
    },
}));
vi.mock('laravel-vue-i18n', () => ({
    I18n: { getSharedInstance: () => ({ loadLanguage }) },
}));

const visit = (props: Record<string, unknown>) =>
    handlers.navigate({ detail: { page: { props } } });

describe('initializePageLocale', () => {
    it('applies a locale the server changed during a visit', () => {
        document.documentElement.lang = 'tr';
        initializePageLocale();

        visit({ locale: 'tr' });
        expect(loadLanguage).not.toHaveBeenCalled();

        visit({ locale: 'en' });
        expect(loadLanguage).toHaveBeenCalledWith('en');
        expect(document.documentElement.lang).toBe('en');

        visit({});
        expect(loadLanguage).toHaveBeenCalledTimes(1);
    });
});
