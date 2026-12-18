import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { install as installRoute } from '@/routes/admin/apps/packages';
import type { AppText } from '@/types/admin';

export type PackageStatus =
    | 'new'
    | 'update'
    | 'current'
    | 'older'
    | 'edited'
    | 'conflict'
    | 'taken';
export type Props = {
    token: string;
    package: {
        slug: string;
        name: string;
        version: string;
        category: string;
        platform: string;
        description: AppText;
        files: string[];
    };
    status: PackageStatus;
    current: string | null;
    diff: string;
};

export function usePackage(props: Readonly<Props>) {
    const page = usePage<{ locale: string }>();
    const description = computed(
        () =>
            (page.props.locale === 'tr'
                ? props.package.description.tr
                : null) ?? props.package.description.en,
    );

    const statuses: Record<
        PackageStatus,
        {
            label: string;
            tone: 'success' | 'warning' | 'danger' | 'neutral';
            installable: boolean;
        }
    > = {
        new: { label: 'New app', tone: 'neutral', installable: true },
        update: { label: 'Update', tone: 'neutral', installable: true },
        current: {
            label: 'Installed already',
            tone: 'neutral',
            installable: false,
        },
        older: { label: 'Older version', tone: 'warning', installable: true },
        edited: {
            label: 'Edited by an administrator',
            tone: 'neutral',
            installable: true,
        },
        conflict: {
            label: 'Version in use changed',
            tone: 'danger',
            installable: false,
        },
        taken: {
            label: 'A custom app has this slug',
            tone: 'danger',
            installable: false,
        },
    };

    const explanations: Record<PackageStatus, string> = {
        new: 'The app is added and offered to customers at once.',
        update: 'The app is updated to this version. Installations keep the version they were installed with.',
        current: 'This version is installed already; there is nothing to do.',
        older: 'This version is older than the installed one. It is stored but not offered.',
        edited: 'An administrator edited this app in place. The version is stored for later and not offered; compare it in the editor.',
        conflict:
            'Installations use this version number with other content. Raise the version in the recipe to change it.',
        taken: 'A custom app already has this slug, so the package cannot be installed.',
    };

    const installing = ref(false);

    const install = () => {
        if (installing.value || !statuses[props.status].installable) return;
        installing.value = true;
        router.post(
            installRoute(props.token),
            {},
            {
                onStart: () => (installing.value = true),
                onFinish: () => (installing.value = false),
            },
        );
    };
    const lineClass = (line: string) => {
        if (line.startsWith('+')) {
            return 'text-status-success-foreground';
        }

        if (line.startsWith('-')) {
            return 'text-status-danger-text';
        }

        return line.startsWith('@@') ? 'text-muted-foreground' : '';
    };
    return {
        description,
        statuses,
        explanations,
        installing,
        install,
        lineClass,
    };
}
