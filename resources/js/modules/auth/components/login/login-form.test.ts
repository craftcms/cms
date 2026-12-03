import {afterEach, expect, it, vi} from 'vite-plus/test';
import {actionClient, ConfigService, http} from '@craftcms/ui';
import CraftLoginForm from './login-form';

afterEach(() => {
  document.body.innerHTML = '';
  ConfigService.resetInstance();
  delete http.defaults.headers['X-CSRF-TOKEN'];
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it.each([true, false])(
  'only resumes the pending form after a successful token refresh (success: %s)',
  async (refreshSucceeds) => {
    ConfigService.getInstance().initialize({csrfTokenValue: 'expired-token'});
    vi.stubGlobal('Craft', {
      csrfTokenName: '_token',
      csrfTokenValue: 'expired-token',
    });
    document.body.innerHTML = `<form id="settings"><input type="hidden" name="_token" value="expired-token"><input name="title" value="Unchanged"></form>
       <form id="other"><input type="hidden" name="_token" value="another-old-token"></form>`;
    const form = document.querySelector<HTMLFormElement>('#settings')!;
    const submitted = vi.fn();
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      submitted(Object.fromEntries(new FormData(form)));
    });

    let finishRefresh!: (value: unknown) => void;
    let failRefresh!: (reason: Error) => void;
    const refresh = new Promise((resolve, reject) => {
      finishRefresh = resolve;
      failRefresh = reject;
    });
    vi.spyOn(actionClient, 'get')
      .mockResolvedValueOnce({
        data: {csrfTokenName: '_token', csrfTokenValue: 'pre-login-token'},
      })
      .mockReturnValueOnce(refresh);
    const fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({returnUrl: '/dashboard'}),
    });
    vi.stubGlobal('fetch', fetch);

    const login = new CraftLoginForm();
    login.showPasskeyBtn = false;
    login.staticEmail = 'admin@example.com';
    login.action = '/login';
    login.addEventListener('craft:login:success', (event) => {
      event.preventDefault();
      form.requestSubmit();
    });
    document.body.append(login);
    await login.updateComplete;
    const password = login.shadowRoot!.querySelector('craft-input-password')!;
    password.value = 'password';
    login
      .shadowRoot!.querySelector('form')!
      .dispatchEvent(new Event('submit', {cancelable: true}));

    await vi.waitFor(() =>
      expect(fetch).toHaveBeenCalledWith(
        '/login',
        expect.objectContaining({
          headers: expect.objectContaining({'X-CSRF-TOKEN': 'pre-login-token'}),
        })
      )
    );
    expect(submitted).not.toHaveBeenCalled();
    if (!refreshSucceeds) {
      failRefresh(new Error('Unable to refresh the session.'));
      await vi.waitFor(() =>
        expect(
          login.shadowRoot!.querySelector('.auth-form__error')?.textContent
        ).toContain('Unable to refresh the session.')
      );
      expect(submitted).not.toHaveBeenCalled();
      return;
    }

    finishRefresh({
      data: {csrfTokenName: '_token', csrfTokenValue: 'post-login-token'},
    });
    await vi.waitFor(() =>
      expect(submitted).toHaveBeenCalledExactlyOnceWith({
        _token: 'post-login-token',
        title: 'Unchanged',
      })
    );
    expect(
      new FormData(document.querySelector<HTMLFormElement>('#other')!).get(
        '_token'
      )
    ).toBe('post-login-token');
    expect(Craft.csrfTokenValue).toBe('post-login-token');
    expect(ConfigService.getInstance().get('csrfTokenValue')).toBe(
      'post-login-token'
    );
    expect(http.defaults.headers['X-CSRF-TOKEN']).toBe('post-login-token');
  }
);

it('resets a password with the emailed code without leaving the login form', async () => {
  // craft-icon fetches its SVG
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));
  const post = vi
    .spyOn(actionClient, 'post')
    .mockResolvedValueOnce({data: {}})
    .mockRejectedValueOnce({
      response: {
        data: {
          message: 'That code isn’t valid.',
          errors: {code: ['That code isn’t valid.']},
        },
      },
    })
    .mockResolvedValueOnce({data: {}});

  const login = new CraftLoginForm();
  login.showPasskeyBtn = false;
  login.showResetPassword = true;
  document.body.append(login);
  await login.updateComplete;

  const buttons = () =>
    Array.from(login.shadowRoot!.querySelectorAll('craft-button'));
  buttons()
    .find((button) => button.textContent?.includes('Forgot password?'))!
    .click();
  await login.updateComplete;

  const pane = login.shadowRoot!.querySelector('craft-login-reset-password')!;
  await pane.updateComplete;
  const field = (id: string) =>
    pane.shadowRoot!.querySelector<HTMLElement & {value: string}>(`#${id}`)!;
  const submit = () =>
    pane
      .shadowRoot!.querySelector('form')!
      .dispatchEvent(new Event('submit', {cancelable: true}));

  field('reset-username').value = 'ada';
  submit();
  await vi.waitFor(() => expect(field('code')).not.toBeNull());

  field('code').value = 'WRNG-CODE';
  field('newPassword').value = 'a-new-password-123';
  submit();
  await vi.waitFor(() =>
    expect(field('code').hasAttribute('invalid')).toBe(true)
  );
  expect(field('code').textContent).toContain('That code isn’t valid.');
  expect(field('newPassword').hasAttribute('invalid')).toBe(false);

  field('code').value = 'ABCD-EFGH';
  submit();
  await vi.waitFor(() =>
    expect(
      login.shadowRoot!.querySelector('.auth-form__error')?.textContent
    ).toContain('Password updated.')
  );
  expect(
    login.shadowRoot!.querySelector('craft-login-reset-password')
  ).toBeNull();
  expect(post).toHaveBeenLastCalledWith('users/set-password', {
    loginName: 'ada',
    code: 'ABCD-EFGH',
    newPassword: 'a-new-password-123',
  });
});
