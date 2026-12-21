/**
 * The pages of Panel settings (docs/adr/0038), listed under it in the menu.
 * The settings each one saves are PanelSettings::CATEGORIES on the server.
 * Titles and descriptions are English keys, translated where they are shown.
 */
export const SETTINGS_CATEGORIES = [
    {
        key: 'servers',
        title: 'Servers',
        description:
            'Creating, reinstalling and moving servers, and the root passwords the panel makes up.',
    },
    {
        key: 'backups',
        title: 'Backups',
        description:
            'When scheduled backups run, how many at once, and how long backups of terminated servers are kept.',
    },
    {
        key: 'network',
        title: 'Network security',
        description: 'Networks no server may open connections to.',
    },
    {
        key: 'usage',
        title: 'Usage and quotas',
        description:
            'Monthly traffic quotas and limits on CPU, memory, disk and network use.',
    },
    {
        key: 'general',
        title: 'Console, drift report and help',
        description:
            'Console session limits, when stopped servers are reported, and the documentation link.',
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
    {
        key: 'branding',
        title: 'Branding',
        description:
            "The panel's name, colour, logo and favicon, and where customers on the console page get help.",
    },
    {
        key: 'panel_backups',
        title: 'Panel backups',
        description:
            'When the panel backs itself up, how many scheduled backups it keeps, and where it sends copies.',
    },
    {
        // Shown only: these stay in .env.
        key: 'environment',
        title: 'Set in .env only',
        description:
            'These protect the panel or depend on how it is installed, so they cannot be changed here.',
    },
] as const;

export type SettingsCategoryKey = (typeof SETTINGS_CATEGORIES)[number]['key'];
