import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import InternalNotes from '@/components/admin/InternalNotes.vue';
import ObservedAddressesCard from '@/components/servers/ObservedAddressesCard.vue';
import ServerLimitsSection from '@/components/servers/ServerLimitsSection.vue';
import TaskList from '@/components/servers/TaskList.vue';
import type { ObservedServer, TaskProgress } from '@/types/admin';

const { visit, permissions } = vi.hoisted(() => ({
    visit: vi.fn(),
    permissions: { value: [] as string[] },
}));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { visit, reload: vi.fn() },
        Link: { template: '<a><slot /></a>' },
        usePage: () => ({
            props: {
                locale: 'en',
                auth: { user: { permissions: permissions.value } },
            },
        }),
        useForm: (initial: Record<string, unknown>) =>
            reactive({
                ...initial,
                errors: {},
                processing: false,
                isDirty: false,
                defaults: vi.fn(),
                reset: vi.fn(),
                clearErrors: vi.fn(),
                submit: vi.fn(),
            }),
    };
});

const global = {
    mocks: {
        $t: (key: string, values: Record<string, string> = {}) =>
            Object.entries(values).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
    },
    stubs: { FormDialog: true },
};

beforeEach(() => {
    visit.mockClear();
    permissions.value = [];
});

const note = {
    uuid: 'n1',
    author: 'Ada',
    body: '<img src=x onerror=alert(1)>\nsecond line',
    is_pinned: true,
    edited_by: null,
    edited_at: null,
    created_at: '2026-12-24T10:00:00Z',
};

it('shows notes as text and only the buttons the administrator may use', () => {
    const props = { subject: 'server' as const, uuid: 'a', notes: [note] };
    const reader = mount(InternalNotes, { props, global });
    expect(reader.find('img').exists()).toBe(false);
    expect(reader.text()).toContain('<img src=x onerror=alert(1)>');
    expect(reader.text()).toContain('Pinned');
    expect(reader.findAll('button')).toHaveLength(0);

    permissions.value = ['notes.manage'];
    const writer = mount(InternalNotes, { props, global });
    expect(writer.find('[data-test="note-add"]').exists()).toBe(true);
    expect(writer.find('[aria-label="Delete note"]').exists()).toBe(false);
});

it('says what is loading, silent, missing or in conflict inside the server', async () => {
    const observed: ObservedServer = {
        available: true,
        observed_at: '2026-12-24T10:00:00Z',
        hostname: 'web1',
        system: 'Debian',
        interfaces: [
            {
                name: 'eth0',
                mac: 'bc:24:11:00:00:01',
                card: 0,
                addresses: [
                    {
                        address: '192.0.2.10',
                        state: 'managed',
                        pool: null,
                        server: null,
                    },
                    {
                        address: '192.0.2.11',
                        state: 'conflict',
                        pool: 'Pool',
                        server: { uuid: 'b', hostname: 'other.example.com' },
                    },
                ],
            },
        ],
        missing: ['192.0.2.12'],
    };
    const card = mount(ObservedAddressesCard, {
        props: { observed: undefined as ObservedServer | null | undefined },
        global,
    });
    expect(card.text()).toContain('Asking the guest agent…');
    await card.setProps({ observed: null });
    expect(card.text()).toContain('Server not running');
    await card.setProps({ observed: { ...observed, available: false } });
    expect(card.text()).toContain('The guest agent did not answer.');
    await card.setProps({ observed });
    expect(card.text()).toContain('Assigned here');
    expect(card.text()).toContain('Belongs to another server');
    expect(card.text()).toContain('other.example.com');
    expect(card.text()).toContain('192.0.2.12');
});

it('marks what differs from the package and lets single limits follow it again', async () => {
    permissions.value = ['servers.backups.schedule'];
    const section = mount(ServerLimitsSection, {
        props: {
            server: 'a',
            limits: {
                package: 'Small',
                billing_system: null,
                external_id: null,
                can_reset: true,
                rows: [
                    {
                        key: 'cpu_cores',
                        value: 4,
                        package: 2,
                        source: 'custom',
                    },
                    {
                        key: 'port_speed_mbps',
                        value: null,
                        package: null,
                        source: 'package',
                    },
                    {
                        key: 'reinstall_limit',
                        value: '3/30',
                        package: null,
                        source: 'custom',
                    },
                    {
                        key: 'backup_schedule',
                        value: 'weekly',
                        package: 'daily',
                        source: 'custom',
                    },
                ],
            },
        },
        global,
    });
    expect(section.find('[data-test="limit-cpu_cores"]').text()).toContain(
        'Custom',
    );
    expect(
        section.find('[data-test="limit-port_speed_mbps"]').text(),
    ).toContain('unlimited');
    // Not every resource permission: no reset; no servers.limits: no button on reinstalls.
    expect(section.find('[data-test="limits-reset"]').exists()).toBe(false);
    expect(
        section.find('[data-test="limit-reinstall_limit"] button').exists(),
    ).toBe(false);
    await section
        .find('[data-test="limit-backup_schedule"] button')
        .trigger('click');
    expect(visit).toHaveBeenCalledOnce();
    expect(visit.mock.calls[0][1].data).toEqual({ schedule: null });
});

it('shows who started a task, how long it took and what it changed', () => {
    const task: TaskProgress = {
        uuid: 't',
        type: 'change_resources',
        status: 'succeeded',
        steps: [],
        created_at: '2026-12-24T10:00:00Z',
        started_at: '2026-12-24T10:00:00Z',
        finished_at: '2026-12-24T10:01:05Z',
        details: {
            actor: 'Ada',
            actor_type: 'user',
            place: { node: 'pve1' },
            facts: {},
            changes: [{ field: 'memory_mib', from: 1024, to: 2048 }],
        },
    };
    const list = mount(TaskList, {
        props: { tasks: [task, { ...task, uuid: 'old', details: null }] },
        global,
    });
    expect(list.findAll('[data-test="task-changes"]')).toHaveLength(1);
    expect(list.find('[data-test="task-changes"]').text()).toMatch(
        /Memory.*1 GiB.*→.*2 GiB/,
    );
    expect(list.find('[data-test="task-details"]').text()).toContain('pve1');
    expect(list.find('[data-test="task-actor"]').text()).toContain('1 min 5 s');
});
