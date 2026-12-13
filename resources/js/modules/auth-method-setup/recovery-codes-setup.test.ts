import {afterEach, expect, it, vi, beforeEach} from 'vite-plus/test';
import './recovery-codes-setup';

const messages = vi.hoisted(() => ({
  showError: vi.fn(),
  showNotice: vi.fn(),
  showSuccess: vi.fn(),
}));
vi.mock('@/modules/messages/messages', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ...messages,
}));
beforeEach(() => {
  Object.values(messages).forEach((fn) => fn.mockReset());
});

afterEach(() => {
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function setup(response: {ok: boolean; status: number; body: unknown}) {
  const refreshListing = vi.fn();
  vi.stubGlobal('Craft', {
    t: (_category: string, message: string) => message,
    authMethodSetup: {refresh: refreshListing},
  });
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue({
      ok: response.ok,
      status: response.status,
      json: async () => response.body,
    })
  );

  const template = document.createElement('template');
  template.innerHTML = `<craft-recovery-codes-setup container-id="setup">
    <form action="/actions/auth/generate-recovery-codes" method="post">
      <button type="submit">Generate recovery codes</button>
    </form>
  </craft-recovery-codes-setup>`;
  document.body.append(template.content.cloneNode(true));

  const host = document.querySelector('craft-recovery-codes-setup')!;
  const button = host.querySelector('button')!;
  button.focus();
  host.querySelector('form')!.requestSubmit(button);

  return {host, refreshListing};
}

it('keeps the form and shows the error when the elevated session has expired', async () => {
  const message = 'This action may only be performed with an elevated session.';
  const {host} = setup({ok: false, status: 423, body: {message}});

  await vi.waitFor(() =>
    expect(messages.showError).toHaveBeenCalledWith(message)
  );
  expect(host.querySelector('form')).not.toBeNull();
  expect(host.querySelector('.auth-method-setup-success-message')).toBeNull();
});

it('moves focus to the success heading after generating codes', async () => {
  const {host} = setup({
    ok: true,
    status: 200,
    body: {message: 'Recovery codes generated.', codes: ['abc-123', 'def-456']},
  });

  await vi.waitFor(() =>
    expect(document.activeElement).toBe(
      host.querySelector('.auth-method-setup-success-message')
    )
  );
  expect(host.querySelector('form')).toBeNull();
  expect([...host.querySelectorAll('li')].map((li) => li.textContent)).toEqual([
    'abc-123',
    'def-456',
  ]);
  expect(messages.showError).not.toHaveBeenCalled();
});

it('refreshes the method listing after generating codes, so the method shows as active', async () => {
  const {host, refreshListing} = setup({
    ok: true,
    status: 200,
    body: {message: 'Recovery codes generated.', codes: ['abc-123']},
  });

  await vi.waitFor(() =>
    expect(
      host.querySelector('.auth-method-setup-success-message')
    ).not.toBeNull()
  );
  expect(refreshListing).toHaveBeenCalledOnce();
});

it('leaves the method listing alone when generating codes fails', async () => {
  const {refreshListing} = setup({
    ok: false,
    status: 423,
    body: {
      message: 'This action may only be performed with an elevated session.',
    },
  });

  await vi.waitFor(() => expect(messages.showError).toHaveBeenCalled());
  expect(refreshListing).not.toHaveBeenCalled();
});
