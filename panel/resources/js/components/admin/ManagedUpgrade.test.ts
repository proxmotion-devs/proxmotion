import {
    DOMWrapper,
    enableAutoUnmount,
    flushPromises,
    mount,
} from '@vue/test-utils';
import { reactive, type App } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { installI18n } from '@/lib/i18n';
import type { UpdateState } from '@/screens/admin/Updates';
import ManagedUpgrade from '../../../../themes/default/components/admin/ManagedUpgrade.vue';

enableAutoUnmount(afterEach);

const target = '1.0.8-beta.2';
// The dialog is drawn outside the component.
const body = new DOMWrapper(document.body);

function view(state: UpdateState) {
    const form = reactive({
        password: '',
        processing: false,
        errors: {} as Record<string, string>,
        clearErrors: vi.fn(),
    });
    const page = mount(ManagedUpgrade, {
        attachTo: document.body,
        props: {
            state,
            target: state === 'none' ? null : target,
            form,
            hint: null,
            setupSteps: [],
            blockers: [],
            status: '',
            operation: null,
            upgrading: state === 'upgrading',
        },
        global: {
            plugins: [(app: App) => installI18n(app, 'en')],
        },
    });
    return { page, form };
}

it('names the release and asks only for the password in a dialog', async () => {
    const { page, form } = view('ready');
    const trigger = page.get('button');
    expect(trigger.text()).toBe('Update to ' + target);
    expect(body.find('input').exists()).toBe(false);
    await trigger.trigger('click');
    await flushPromises();

    const dialog = body.get('[role="dialog"]');
    expect(dialog.text()).toContain('Update to ' + target);
    expect(dialog.text()).toContain('unavailable during the upgrade');
    expect(dialog.findAll('input')).toHaveLength(1);
    const password = dialog.get('input[type="password"]');
    expect(password.attributes('autocomplete')).toBe('current-password');
    expect(dialog.get('label').attributes('for')).toBe(
        password.attributes('id'),
    );
    const confirm = dialog.get('button[type="submit"]');
    expect(confirm.attributes('disabled')).toBeDefined();
    await password.setValue('secret');
    expect(form.password).toBe('secret');
    expect(confirm.attributes('disabled')).toBeUndefined();
    await dialog.get('form').trigger('submit');
    expect(page.emitted('start')).toHaveLength(1);
    await page.setProps({ form: { ...form, processing: true } });
    expect(confirm.attributes('disabled')).toBeDefined();
});

it('clears passwords on cancellation and release changes', async () => {
    const { page, form } = view('ready');
    const trigger = page.get('button');
    await trigger.trigger('click');
    await flushPromises();
    await body.get('input').setValue('secret');
    await body.get('form button[type="button"]').trigger('click');
    await flushPromises();
    expect(form.password).toBe('');
    expect(form.clearErrors).toHaveBeenCalled();

    await trigger.trigger('click');
    await flushPromises();
    await body.get('input').setValue('secret');
    await page.setProps({ target: '1.0.9' });
    await flushPromises();
    expect(form.password).toBe('');
    expect(trigger.attributes('aria-expanded')).toBe('false');
    expect(page.emitted('start')).toBeUndefined();
});

it('disables the action while checking the selected version', () => {
    const { page } = view('checking');
    expect(page.get('button').text()).toBe('Checking…');
    expect(page.get('button').attributes('disabled')).toBeDefined();
    expect(body.find('form').exists()).toBe(false);
});

it('shows the phase and log instead of an update action', async () => {
    const { page } = view('upgrading');
    await page.setProps({
        status: 'Running',
        operation: {
            target,
            status: 'running',
            observation: { phase: 'running', logs: ['Migrating', 'Done'] },
        },
    });

    expect(page.get('[role="status"]').text()).toContain('Running');
    expect(page.get('pre').text()).toBe('Migrating\nDone');
    expect(page.find('button').exists()).toBe(false);
});

it('explains an unsigned release without offering installation', async () => {
    const { page } = view('unsigned');
    await page.setProps({ hint: 'The signature of :version failed.' });
    expect(page.text()).toContain('The signature of ' + target + ' failed.');
    expect(page.find('button').exists()).toBe(false);
});
