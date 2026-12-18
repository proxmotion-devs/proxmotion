import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { nextTick, reactive } from 'vue';
import TypedConfirmDialog from '@/components/admin/TypedConfirmDialog.vue';

const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));

vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    useForm: (data: Record<string, string>) => {
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            clearErrors: () => {},
            reset: () => Object.assign(form, data),
            submit,
        });

        return form;
    },
}));

const mountDialog = () =>
    mount(TypedConfirmDialog, {
        props: {
            server: 'abc',
            operation: 'terminate' as const,
            hostname: 'web1.example.com',
            title: 'Delete this server?',
            description: 'This cannot be undone.',
            label: 'Delete server',
            submitLabel: 'Delete server',
            destructive: true,
        },
        attrs: { 'data-test': 'server-delete' },
        global: { mocks: { $t: (key: string) => key } },
        attachTo: document.body,
    });

const submitButton = () =>
    Array.from(document.body.querySelectorAll('button')).find(
        (button) =>
            button.getAttribute('type') === 'submit' &&
            button.textContent?.includes('Delete server'),
    );

describe('TypedConfirmDialog', () => {
    afterEach(() => {
        submit.mockClear();
        document.body.innerHTML = '';
    });

    it.each(['target', 'hostname', 'eligibility'])(
        'discards a typed choice on %s changes',
        async (kind) => {
            const wrapper = mountDialog();
            await wrapper.get('[data-test="server-delete"]').trigger('click');
            await nextTick();
            const input = document.querySelector<HTMLInputElement>(
                'input[id^="confirm-hostname-"]',
            )!;
            input.value = 'web1.example.com';
            input.dispatchEvent(new Event('input'));
            await nextTick();
            const form = input.closest('form')!;
            if (kind === 'target')
                await wrapper.setProps({
                    server: 'other',
                });
            if (kind === 'hostname')
                await wrapper.setProps({ hostname: 'renamed.example.com' });
            if (kind === 'eligibility')
                await wrapper.setProps({ disabled: true });
            form.dispatchEvent(new Event('submit'));
            expect(submit).not.toHaveBeenCalled();
            expect(
                wrapper.getComponent({ name: 'FormDialog' }).props('open'),
            ).toBe(false);
            wrapper.unmount();
        },
    );

    it('passes attributes to its trigger button', () => {
        const wrapper = mountDialog();

        expect(wrapper.find('[data-test="server-delete"]').text()).toContain(
            'Delete server',
        );
        wrapper.unmount();
    });

    it('keeps the confirm button disabled until the hostname matches', async () => {
        const wrapper = mountDialog();
        await wrapper.find('[data-test="server-delete"]').trigger('click');
        await nextTick();

        const input = document.body.querySelector<HTMLInputElement>(
            'input[id^="confirm-hostname-"]',
        );
        expect(input).not.toBeNull();
        // The hostname is shown as text, not as a placeholder that looks typed.
        expect(input!.hasAttribute('placeholder')).toBe(false);
        expect(
            document.body.querySelector('[data-test="confirm-hostname-target"]')
                ?.textContent,
        ).toContain('web1.example.com');
        expect(submitButton()?.hasAttribute('disabled')).toBe(true);

        input!.value = 'web2.example.com';
        input!.dispatchEvent(new Event('input'));
        await nextTick();
        expect(submitButton()?.hasAttribute('disabled')).toBe(true);

        input!.value = ' WEB1.example.com ';
        input!.dispatchEvent(new Event('input'));
        await nextTick();
        expect(submitButton()?.hasAttribute('disabled')).toBe(false);

        submitButton()!.closest('form')!.dispatchEvent(new Event('submit'));
        await nextTick();
        expect(submit).toHaveBeenCalledOnce();
        wrapper.unmount();
    });
});
