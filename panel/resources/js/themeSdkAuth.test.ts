import CompassConfirm from '../../themes/compass/pages/auth/ConfirmPassword.vue';
import { mount, enableAutoUnmount } from '@vue/test-utils';
import CompassLogin from '../../themes/compass/pages/auth/Login.vue';
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import { afterEach, it, expect, vi } from 'vite-plus/test';
import {
    useAccountSecurity,
    useTwoFactorSettings,
    usePasskeyManagement,
    useLogin,
    useConfirmPassword,
    useForgotPassword,
    useVerifyEmail,
    useResetPassword,
    useTwoFactorChallenge,
    usePasskeyChallenge,
} from '@proxmotion/theme-sdk';
const { challenge } = vi.hoisted(() => ({ challenge: vi.fn() }));
vi.mock('@laravel/passkeys/vue', () => ({ usePasskeyVerify: challenge }));
vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    Head: { render: () => null },
    setLayoutProps: vi.fn(),
    useHttp: () => ({ submit: request }),
}));
const request = vi.fn();
it('keeps the Compass password fallback usable without passkeys or reset links', async () => {
    challenge.mockReturnValueOnce({ isSupported: false });
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const view = mount(CompassLogin, {
        props: { canResetPassword: false },
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(view.find('a').exists()).toBe(false);
    await view.get('input[type=email]').setValue('guest@example.test');
    await view.get('input[type=password]').setValue('temporary');
    await view.get('form').trigger('submit');
    expect(post.mock.calls[0][1]).toMatchObject({
        email: 'guest@example.test',
        password: 'temporary',
    });
});
enableAutoUnmount(afterEach);
afterEach(() => {
    vi.restoreAllMocks();
    challenge.mockClear();
    request.mockReset();
});
function setup<T>(factory: () => T) {
    let model!: T;
    const wrapper = mount({
        setup() {
            model = factory();
            return () => null;
        },
    });
    return { model, wrapper };
}
it('limits password recovery links and clears credentials on disposal', () => {
    const { model, wrapper } = setup(() =>
        useLogin({ canResetPassword: false }),
    );
    expect(model.resetPassword()).toBeUndefined();
    model.form.password = 'secret';
    model.form.remember = true;
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    model.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        remember: true,
        password: 'secret',
    });
    wrapper.unmount();
    expect(model.form.password).toBe('');
    const confirmation = setup(useConfirmPassword);
    confirmation.model.form.password = 'secret';
    confirmation.wrapper.unmount();
    expect(confirmation.model.form.password).toBe('');
});
it('binds resets to the issued token and email and clears stale input', () => {
    const props = reactive({
        email: 'guest@example.test',
        token: 'issued',
        passwordRules: '',
    });
    const { model } = setup(() => useResetPassword(props));
    model.form.email = 'other';
    model.form.password = 'secret';
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    model.submit();
    expect(post.mock.calls[0][1]).toMatchObject({
        token: 'issued',
        email: props.email,
    });
    props.token = 'replacement';
    expect(model.form.password).toBe('');
});
it('submits only the selected challenge and clears old errors', () => {
    const { model } = setup(useTwoFactorChallenge);
    model.form.code = '123456';
    model.form.setError('code', 'error');
    model.toggleRecoveryMode();
    expect(model.form.code).toBe('');
    expect(model.form.errors).toEqual({});
    model.form.recovery_code = 'backup';
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    model.submit();
    expect(post.mock.calls[0][1]).toEqual({ recovery_code: 'backup' });
    model.toggleRecoveryMode();
    expect(model.form.recovery_code).toBe('');
});
it('keeps verification and reset requests separate', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const forgot = setup(useForgotPassword).model;
    forgot.form.email = 'guest@example.test';
    forgot.submit();
    setup(useVerifyEmail).model.submit();
    expect(post.mock.calls[0][0]).not.toEqual(post.mock.calls[1][0]);
    expect(post.mock.calls[1][1]).toEqual({});
});
it('uses confirmation endpoints and ignores a late passkey result', () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    const { wrapper } = setup(() => usePasskeyChallenge('confirm'));
    const config = challenge.mock.calls[0][0];
    expect(config.routes.options).toBeTruthy();
    config.onSuccess({ redirect: '/intended' });
    expect(visit).toHaveBeenCalledWith('/intended');
    wrapper.unmount();
    config.onSuccess({ redirect: '/late' });
    expect(visit).toHaveBeenCalledOnce();
});

it('clears all password fields and rejects unavailable passkey actions', () => {
    const { wrapper, model } = setup(useAccountSecurity);
    model.form.current_password = 'old';
    model.form.password = 'new';
    model.form.password_confirmation = 'new';
    wrapper.unmount();
    expect(model.form.data()).toEqual({
        current_password: '',
        password: '',
        password_confirmation: '',
    });
    const remove = vi.spyOn(router, 'delete').mockImplementation(() => {});
    setup(() =>
        usePasskeyManagement({ canManagePasskeys: false }),
    ).model.remove(2, vi.fn());
    expect(remove).not.toHaveBeenCalled();
});
it('keeps recovery codes scoped and rejects late responses', async () => {
    const props = reactive({
        canManageTwoFactor: true,
        twoFactorEnabled: true,
    });
    const { model, wrapper } = setup(() => useTwoFactorSettings(props));
    expect(request).not.toHaveBeenCalled();
    request.mockResolvedValueOnce(['one']);
    await model.toggleCodes();
    expect(model.recoveryCodesList.value).toEqual(['one']);
    await model.toggleCodes();
    expect(model.recoveryCodesList.value).toEqual([]);
    request.mockResolvedValueOnce(['late']);
    const loading = model.toggleCodes();
    wrapper.unmount();
    await loading;
    expect(model.recoveryCodesList.value).toEqual([]);
});
it('drops setup replies after dismissal and keeps disabled settings inert', async () => {
    const props = reactive({
        canManageTwoFactor: false,
        twoFactorEnabled: false,
    });
    const { model } = setup(() => useTwoFactorSettings(props));
    const submit = vi.spyOn(model.action, 'submit');
    model.start();
    expect(submit).not.toHaveBeenCalled();
    props.canManageTwoFactor = true;
    request
        .mockResolvedValueOnce({ svg: 'qr' })
        .mockResolvedValueOnce({ secretKey: 'temporary' });
    model.open.value = true;
    model.open.value = false;
    await Promise.resolve();
    expect(model.manualSetupKey.value).toBeNull();
    expect(model.qrCodeSvg.value).toBeNull();
});

it('only offers passkey confirmation for an enrolled account on a supported browser', async () => {
    challenge.mockReturnValueOnce({ isSupported: true });
    const view = mount(CompassConfirm, {
        props: { hasPasskeys: false },
        global: { mocks: { $t: (key: string) => key } },
    });
    expect(view.text()).not.toContain('Confirm with passkey');
    expect(view.find('input[type=password]').exists()).toBe(true);
    await view.setProps({ hasPasskeys: true });
    expect(view.text()).toContain('Confirm with passkey');
});
