import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { nextTick } from 'vue';
import DraftRunDialog from '@/components/admin/DraftRunDialog.vue';

import { draftConfirmation } from '@/screens/admin/os-templates/confirmation';
const { submit } = vi.hoisted(() => ({ submit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ router: { visit: submit } }));
const submitButton = () =>
    Array.from(document.body.querySelectorAll('button')).find(
        (button) => button.getAttribute('type') === 'submit',
    );

describe('DraftRunDialog', () => {
    afterEach(() => {
        submit.mockClear();
        document.body.innerHTML = '';
    });

    it('runs the draft only once the hostname is typed again', async () => {
        const started = vi.fn();
        const form = draftConfirmation(
            'web1.example.com',
            { url: '/admin/os-templates/t/scripts/x/run', method: 'post' },
            { server: 'abc', draft: true, trace: false },
            started,
        );
        submit.mockImplementationOnce((_, options) => options.onSuccess());
        const wrapper = mount(DraftRunDialog, {
            props: {
                open: true,
                form,
            },
            global: { mocks: { $t: (key: string) => key } },
            attachTo: document.body,
        });
        await nextTick();

        expect(
            document.body.querySelector('[data-test="confirm-hostname-target"]')
                ?.textContent,
        ).toContain('web1.example.com');
        expect(submitButton()?.hasAttribute('disabled')).toBe(true);

        const input = document.body.querySelector<HTMLInputElement>(
            'input[id^="draft-run-hostname-"]',
        )!;
        input.value = 'WEB1.example.com ';
        input.dispatchEvent(new Event('input'));
        await nextTick();
        expect(submitButton()?.hasAttribute('disabled')).toBe(false);

        submitButton()!.closest('form')!.dispatchEvent(new Event('submit'));
        await nextTick();

        expect(submit).toHaveBeenCalledOnce();
        expect(submit.mock.calls[0][1].data).toEqual({
            server: 'abc',
            draft: true,
            trace: false,
            confirm_hostname: 'WEB1.example.com ',
        });
        expect(started).toHaveBeenCalledOnce();
        expect(wrapper.emitted('update:open')).toEqual([[false]]);
        wrapper.unmount();
    });
});
