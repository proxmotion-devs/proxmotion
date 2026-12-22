import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { expect, it } from 'vite-plus/test';
import ManagedUpgrade from '../../../../themes/default/components/admin/ManagedUpgrade.vue';

function form(confirm = '', password = '') {
    return reactive({
        target: '',
        channel: '',
        plan: '',
        confirm_version: confirm,
        password,
        processing: false,
        errors: {},
    });
}

function view(props: Record<string, unknown>) {
    return mount(ManagedUpgrade, {
        props: { target: '1.0.8-beta.2', ...props } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
}

it('says why the version cannot be installed from the page', () => {
    const page = view({
        available: false,
        hint: 'The signature of :version failed.',
        form: form(),
    });

    expect(page.text()).toContain('The signature of :version failed.');
    expect(page.find('form').exists()).toBe(false);
});

it('shows nothing while the agent is still being asked', () => {
    const page = view({ available: false, hint: null, form: form() });

    expect(page.find('section').exists()).toBe(false);
});

it('names the Docker commands on a panel that runs in Docker', () => {
    const text = view({ available: false, compose: true, form: form() }).text();

    expect(text).toContain('docker compose pull');
    expect(text).not.toContain('--with-agent');
});

it('offers the install only once the version is typed and a password given', async () => {
    const page = view({ available: true, form: form('1.0.8', 'secret') });
    expect(page.find('button').attributes('disabled')).toBeDefined();

    await page.setProps({ form: form('1.0.8-beta.2', 'secret') as never });
    expect(page.find('button').attributes('disabled')).toBeUndefined();

    await page.find('form').trigger('submit');
    expect(page.emitted('start')).toHaveLength(1);
});

it('shows the phase and output of a running upgrade', () => {
    const page = view({
        available: false,
        form: form(),
        status: 'Running',
        operation: {
            target: '1.0.8-beta.2',
            status: 'running',
            observation: { phase: 'running', logs: ['Migrating', 'Done'] },
        },
    });

    expect(page.find('[role="status"]').text()).toContain('Running');
    expect(page.find('pre').text()).toBe('Migrating\nDone');
});
