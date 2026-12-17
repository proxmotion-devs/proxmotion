import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vite-plus/test';
import NodeDisksTable from '@/components/admin/NodeDisksTable.vue';
import type { NodeDisk } from '@/types/admin';
import type { NodeStorage } from '@/types/dashboard';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a><slot /></a>' },
    usePage: () => ({ props: { locale: 'en' } }),
    useForm: () => ({ delete: vi.fn(), processing: false }),
    router: { delete: vi.fn() },
}));

const disk: NodeDisk = {
    id: 1,
    devpath: '/dev/sda',
    model: 'Example',
    serial: null,
    type: 'ssd',
    size_bytes: 1024 ** 4,
    used: 'LVM',
    smart: 'PASSED',
    wearout: 90,
    temperature_celsius: 40,
    health: 'ok',
    health_problems: [],
    is_present: true,
};

const storage = (overrides: Partial<NodeStorage>): NodeStorage => ({
    id: 1,
    name: 'local-lvm',
    type: 'lvmthin',
    is_shared: false,
    is_available: true,
    total_bytes: null,
    used_bytes: null,
    health: 'ok',
    health_problems: [],
    metadata_used_bytes: null,
    metadata_total_bytes: null,
    ...overrides,
});

describe('NodeDisksTable', () => {
    it('lists the storages on each disk with their servers', () => {
        const wrapper = mount(NodeDisksTable, {
            props: {
                disks: [disk],
                error: null,
                storages: [
                    storage({
                        disk_devpaths: ['/dev/sda'],
                        servers: [
                            {
                                uuid: 's1',
                                hostname: 'web1',
                                status: 'active',
                                disk_bytes: 1,
                            },
                        ],
                    }),
                    storage({
                        id: 2,
                        name: 'local',
                        disk_devpaths: ['/dev/sda'],
                        disk_guessed: true,
                        servers: [],
                    }),
                    storage({ id: 3, name: 'nfs', disk_devpaths: [] }),
                ],
            },
            global: {
                stubs: { ConfirmDelete: true },
                mocks: {
                    $t: (key: string, replace?: Record<string, string>) =>
                        Object.entries(replace ?? {}).reduce(
                            (text, [name, value]) =>
                                text.replace(`:${name}`, value),
                            key,
                        ),
                },
            },
        });

        const cell = wrapper.get('[data-test="disk-storages-/dev/sda"]').text();
        expect(cell).toContain('local-lvm · 1 servers');
        expect(cell).toMatch(/local · 0 servers\s+\(estimated\)/);
        expect(cell).not.toContain('nfs');
    });
});
