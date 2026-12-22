import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import BackupsSection from '@/components/servers/BackupsSection.vue';
import type { ServerBackup, ServerBackups } from '@/types/admin';

const { submit, submitted } = vi.hoisted(() => ({
    submit: vi.fn(),
    submitted: { value: null as Record<string, unknown> | null },
}));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        usePage: () => ({ props: { locale: 'en' } }),
        useForm: (initial: Record<string, unknown>) => {
            let data = { ...initial };
            let transformer = (values: Record<string, unknown>) => values;
            const form: Record<string, unknown> = reactive({
                ...data,
                errors: {},
                processing: false,
                defaults: (values: Record<string, unknown>) => {
                    data = { ...data, ...values };
                },
                reset: () => Object.assign(form, data),
                clearErrors: () => {
                    form.errors = {};
                },
                transform: (
                    callback: (
                        values: Record<string, unknown>,
                    ) => Record<string, unknown>,
                ) => {
                    transformer = callback;

                    return form;
                },
                submit: (
                    route: unknown,
                    options: { onSuccess?: () => void } = {},
                ) => {
                    submitted.value = transformer({ ...form });
                    submit(route, options);
                    options.onSuccess?.();
                },
            });

            return form;
        },
    };
});

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/routes/admin/servers', async (original) => ({
    ...(await original<typeof import('@/routes/admin/servers')>()),
    backupSchedule: (server: string) => ({
        url: `/admin/servers/${server}/backup-schedule`,
        method: 'put',
    }),
}));

vi.mock('@/composables/useDateTime', () => ({
    useDateTime: () => ({ formatDateTime: (iso: string) => iso }),
}));

vi.mock('@/routes/admin/servers/backups', async (original) => ({
    ...(await original<typeof import('@/routes/admin/servers/backups')>()),
    store: (server: string) => ({
        url: `/admin/servers/${server}/backups`,
        method: 'post',
    }),
    restore: (args: { server: string; backup: string }) => ({
        url: `/admin/servers/${args.server}/backups/${args.backup}/restore`,
        method: 'post',
    }),
    destroy: (args: { server: string; backup: string }) => ({
        url: `/admin/servers/${args.server}/backups/${args.backup}`,
        method: 'delete',
    }),
}));

const backup = (
    n: number,
    overrides: Partial<ServerBackup> = {},
): ServerBackup => ({
    id: `backup-${n}`,
    kind: 'manual',
    label: `Backup ${n}`,
    size_bytes: 1024 ** 3,
    os_template: 'Ubuntu 24.04',
    created_at: '2026-10-29T01:00:00+00:00',
    storage: 'backup-nfs',
    restorable: true,
    unrestorable_reason: null,
    ...overrides,
});

const schedule = (
    overrides: Partial<ServerBackups['schedule']> = {},
): ServerBackups['schedule'] => ({
    own: null,
    package: 'none',
    effective: 'none',
    timezone: 'UTC',
    next_at: null,
    blocked: null,
    ...overrides,
});

const mountSection = (
    items: ServerBackup[],
    overrides: Partial<ServerBackups> = {},
    props: { busy?: boolean; terminated?: boolean } = {},
) =>
    mount(BackupsSection, {
        props: {
            server: 'server-uuid',
            hostname: 'vps1.example.com',
            backups: {
                items,
                slots: 2,
                replaces: null,
                unavailable: null,
                storage: 'backup-nfs',
                schedule: schedule(),
                ...overrides,
            },
            busy: props.busy ?? false,
            terminated: props.terminated ?? false,
        },
        global: {
            mocks: { $t: (text: string) => text },
            stubs: {
                ConfirmDelete: true,
                FormDialog: {
                    props: {
                        title: String,
                        submitDisabled: Boolean,
                        destructive: Boolean,
                    },
                    emits: ['submit'],
                    template:
                        '<form :data-dialog="title" :data-submit-disabled="String(!!submitDisabled)" :data-destructive="String(!!destructive)" @submit.prevent="$emit(\'submit\')"><slot /></form>',
                },
            },
        },
    });

describe('BackupsSection', () => {
    beforeEach(() => {
        submit.mockClear();
        submitted.value = null;
    });

    it('lists the backups with size, system and storage', () => {
        const wrapper = mountSection([backup(1)]);

        const rows = wrapper.findAll('[data-test="backup"]');
        expect(rows).toHaveLength(1);
        expect(rows[0].text()).toContain('Backup 1');
        expect(rows[0].text()).toContain('1 GiB');
        expect(rows[0].text()).toContain('Ubuntu 24.04');
        expect(rows[0].text()).toContain('backup-nfs');
        expect(wrapper.find('[data-test="backup-count"]').text()).toBe('1 / 2');
    });

    it('offers no new backup when the slots are full or none can be taken', () => {
        expect(
            mountSection([backup(1), backup(2)])
                .find('[data-test="take-backup"]')
                .attributes('disabled'),
        ).toBeDefined();

        const unavailable = mountSection([], {
            unavailable: 'No storage is marked for backups.',
        });
        expect(
            unavailable
                .find('[data-test="take-backup"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(
            unavailable.find('[data-test="backups-unavailable"]').text(),
        ).toBe('No storage is marked for backups.');
    });

    it('names the scheduled backup that will be lost and confirms its id', async () => {
        const first = backup(1, { kind: 'scheduled' });
        const wrapper = mountSection(
            [first, backup(2, { kind: 'scheduled' })],
            {
                replaces: first,
            },
        );
        const button = wrapper.get('[data-test="take-backup"]');
        expect(button.attributes('disabled')).toBeUndefined();
        await button.trigger('click');
        const form = wrapper.get('form[data-dialog="Take backup"]');
        expect(form.attributes('data-destructive')).toBe('true');
        expect(form.text()).toContain('The oldest scheduled backup');
        expect(form.text()).not.toContain(first.id);
        expect(form.text()).toContain('even if the new backup fails');
        await form.trigger('submit');
        expect(submitted.value?.confirm_replacement).toBe(first.id);
    });

    it('does not confirm a different scheduled backup after a refresh', async () => {
        const first = backup(1, { kind: 'scheduled' });
        const wrapper = mountSection([first], { slots: 1, replaces: first });
        await wrapper.get('[data-test="take-backup"]').trigger('click');
        const next = backup(2, { kind: 'scheduled' });
        await wrapper.setProps({
            backups: {
                ...wrapper.props('backups'),
                items: [next],
                replaces: next,
            },
        });
        await wrapper.get('form[data-dialog="Take backup"]').trigger('submit');
        expect(submit).not.toHaveBeenCalled();
    });

    it('offers monthly backups and shows the next time in the panel zone', async () => {
        const wrapper = mountSection([], {
            schedule: schedule({
                package: 'monthly',
                effective: 'monthly',
                timezone: 'Europe/Istanbul',
                next_at: '2026-11-03T22:10:00+00:00',
            }),
        });
        const row = wrapper.get('[data-test="backup-schedule"]');
        expect(row.text()).toContain('Every month');
        expect(row.text()).toContain('Europe/Istanbul');
        expect(row.text()).toContain('Nov 4, 2026');
        await wrapper
            .get('[data-test="change-backup-schedule"]')
            .trigger('click');
        await wrapper.get('#backup_schedule').setValue('monthly');
        await wrapper
            .get('form[data-dialog="Backup schedule"]')
            .trigger('submit');
        expect(submitted.value).toEqual({ schedule: 'monthly' });
    });

    it('does not restore a backup the server cannot reach', () => {
        const wrapper = mountSection([
            backup(1, {
                restorable: false,
                unrestorable_reason: 'This backup is on another cluster.',
            }),
        ]);

        expect(
            wrapper.find('[data-test="restore-backup"]').attributes('disabled'),
        ).toBeDefined();
        expect(wrapper.find('[data-test="backup-unrestorable"]').text()).toBe(
            'This backup is on another cluster.',
        );
    });

    it('keeps the destructive restore locked until the hostname matches', async () => {
        const wrapper = mountSection([backup(1)]);

        await wrapper.find('[data-test="restore-backup"]').trigger('click');
        const dialog = () => wrapper.find('form[data-dialog="Restore backup"]');

        expect(dialog().attributes('data-destructive')).toBe('true');
        expect(dialog().attributes('data-submit-disabled')).toBe('true');
        // The hostname is shown as text to copy, not as a hint or placeholder.
        expect(
            dialog().find('[data-test="confirm-hostname-target"]').text(),
        ).toContain('vps1.example.com');

        await wrapper
            .find('#backup_confirm_hostname')
            .setValue('  VPS1.example.com ');
        expect(dialog().attributes('data-submit-disabled')).toBe('false');
    });

    it('restores a backup once the hostname is typed', async () => {
        const wrapper = mountSection([backup(1)]);

        await wrapper.find('[data-test="restore-backup"]').trigger('click');
        await wrapper
            .find('#backup_confirm_hostname')
            .setValue('vps1.example.com');
        await wrapper
            .find('form[data-dialog="Restore backup"]')
            .trigger('submit');

        expect(submitted.value?.confirm_hostname).toBe('vps1.example.com');
        expect(submit).toHaveBeenCalledWith(
            {
                url: '/admin/servers/server-uuid/backups/backup-1/restore',
                method: 'post',
            },
            expect.anything(),
        );
    });

    it('shows the schedule that applies and when the next backup is due', () => {
        const wrapper = mountSection(
            [backup(1, { kind: 'scheduled', label: null })],
            {
                schedule: schedule({
                    package: 'daily',
                    effective: 'daily',
                    next_at: '2026-11-03T01:10:00+00:00',
                }),
            },
        );

        const row = wrapper.find('[data-test="backup-schedule"]');
        expect(row.text()).toContain('Every day');
        expect(row.text()).toContain("package's schedule");
        expect(row.text()).toContain('UTC');
        expect(
            wrapper.find('[data-test="backup-schedule-next"]').text(),
        ).toContain('Next scheduled backup: Nov 3, 2026');
        expect(wrapper.find('[data-test="backup"]').text()).toContain(
            'Scheduled backup',
        );
        expect(wrapper.find('[data-test="backup-scheduled"]').exists()).toBe(
            true,
        );
    });

    it('says why no scheduled backup is taken', () => {
        const wrapper = mountSection([backup(1), backup(2)], {
            schedule: schedule({
                own: 'weekly',
                effective: 'weekly',
                blocked: 'Manual backups fill every backup slot.',
            }),
        });

        expect(
            wrapper.find('[data-test="backup-schedule-source"]').text(),
        ).toContain("server's own schedule");
        expect(
            wrapper.find('[data-test="backup-schedule-blocked"]').text(),
        ).toBe('Manual backups fill every backup slot.');
        expect(
            wrapper.find('[data-test="backup-schedule-next"]').exists(),
        ).toBe(false);
    });

    it("saves the server's own schedule, or none for its package's", async () => {
        const wrapper = mountSection([], {
            schedule: schedule({ own: 'weekly', effective: 'weekly' }),
        });

        await wrapper
            .find('[data-test="change-backup-schedule"]')
            .trigger('click');
        expect(
            (wrapper.find('#backup_schedule').element as HTMLSelectElement)
                .value,
        ).toBe('weekly');

        await wrapper.find('#backup_schedule').setValue('');
        await wrapper
            .find('form[data-dialog="Backup schedule"]')
            .trigger('submit');

        expect(submitted.value).toEqual({ schedule: null });
        expect(submit).toHaveBeenCalledWith(
            {
                url: '/admin/servers/server-uuid/backup-schedule',
                method: 'put',
            },
            expect.anything(),
        );
    });

    it('only offers deleting the kept backups of a terminated server', () => {
        const wrapper = mountSection(
            [backup(1)],
            { schedule: schedule({ package: 'daily', effective: 'daily' }) },
            { terminated: true },
        );

        expect(wrapper.find('[data-test="take-backup"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="restore-backup"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="backup-schedule"]').exists()).toBe(
            false,
        );
        expect(wrapper.findAll('[data-test="backup"]')).toHaveLength(1);
    });
});
