import { mount } from '@vue/test-utils';
import { expect, it } from 'vite-plus/test';
import { nextTick } from 'vue';
import { useBackupDestination } from '@proxmotion/theme-sdk';

it('clears connection credentials on close and edits only target metadata', async () => {
    let state!: ReturnType<typeof useBackupDestination>;
    const wrapper = mount({
        setup() {
            state = useBackupDestination();
            return () => null;
        },
    });
    state.show();
    state.form.secret = 'fixture';
    await nextTick();
    state.open.value = false;
    await nextTick();
    expect(state.form.secret).toBe('');
    state.show({
        uuid: 'a',
        name: 'archive',
        is_active: true,
        type: 'sftp',
        customers: false,
        retention_days: null,
    });
    expect(state.form.name).toBe('archive');
    expect(state.form.password).toBe('');
    wrapper.unmount();
});
