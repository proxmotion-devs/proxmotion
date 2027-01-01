import type { Directive } from 'vue';
import type { Auth } from '@/types/auth';
import type { SharedModule } from '@/types/navigation';
import type { Branding, ReverbClient } from '@/types/ui';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            branding: Branding;
            /** What the visitor adjusted in this theme (docs/adr/0113). */
            themeSettings?: {
                values: Record<string, string | number | boolean | null>;
                css: string;
            };
            locale: string;
            /** The time zone of Panel settings > General. */
            timezone?: string;
            customerMaintenance?: {
                active: boolean;
                message: string | null;
                until: string | null;
            } | null;
            availableLocales: string[];
            auth: Auth;
            manageThemes: boolean;
            /** Only on the pages of signed-in administrators. */
            reverb?: ReverbClient | null;
            /** Modules the administrator may open that have navigation pages (docs/adr/0115). */
            moduleLinks?: { title: string; href: string }[];
            modules?: SharedModule[];
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
