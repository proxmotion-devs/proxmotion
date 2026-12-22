/**
 * The pages of Panel settings (docs/adr/0038), listed under it in the menu.
 * The settings each one saves are PanelSettings::CATEGORIES on the server.
 * Titles and descriptions are English keys, translated where they are shown.
 */
export const SETTINGS_CATEGORIES = [
    {
        key: 'general',
        title: 'General',
        description:
            'Customer maintenance, time zone, console limits, drift reports and help.',
    },
    {
        key: 'branding',
        title: 'Branding',
        description:
            "The panel's name, colour, logo and favicon, and where customers on the console page get help.",
    },
    {
        key: 'security',
        title: 'Security',
        description:
            'Where the panel can be opened from, networks no server may open connections to, and the protections set in .env.',
    },
    {
        key: 'servers',
        title: 'Servers',
        description:
            'Creating, reinstalling and moving servers, and the root passwords the panel makes up.',
    },
    {
        key: 'usage',
        title: 'Usage and quotas',
        description:
            'Monthly traffic quotas and limits on CPU, memory, disk and network use.',
    },
    {
        key: 'backups',
        title: 'Backups',
        description:
            'Backups of the servers and of the panel itself: when they run, how many are kept, and where copies go.',
    },
    {
        key: 'monitoring',
        title: 'Monitoring',
        description:
            "How often the dashboard's live figures are read, and when they raise an alert.",
    },
    {
        key: 'notifications',
        title: 'Notifications',
        description: 'Email to administrators about failures and other events.',
    },
] as const;

export type SettingsCategoryKey = (typeof SETTINGS_CATEGORIES)[number]['key'];
