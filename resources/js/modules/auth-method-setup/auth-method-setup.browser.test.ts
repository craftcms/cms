import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import '@craftcms/ui/components/button/button';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {elevatedSessionManager} from '@/modules/auth/elevated-session/manager';
import {AuthMethodSetup} from './auth-method-setup';

function listing(button: string): string {
  return `<div id="auth-method-setup">
    <div class="auth-method" data-method="totp">
      <h3>Authenticator App</h3>
      ${button}
    </div>
  </div>`;
}

const setUpButton =
  '<craft-button type="button" class="auth-method-setup-btn">Set up</craft-button>';
const actionsButton =
  '<craft-action-menu><craft-button type="button" slot="invoker" aria-label="Actions">…</craft-button></craft-action-menu>';

beforeEach(() => {
  vi.stubGlobal('Craft', {slideoutPosition: 'end'});
  vi.spyOn(elevatedSessionManager, 'require').mockResolvedValue(true);
  vi.spyOn(actionClient, 'post').mockImplementation(async (action) => ({
    data:
      action === 'auth/method-setup-html'
        ? {
            html: '<h1>Authenticator App Setup</h1>',
            methodName: 'Authenticator App',
            containerId: 'auth-method-setup-slideout',
            headHtml: '',
            bodyHtml: '',
          }
        : {html: listing(actionsButton), headHtml: '', bodyHtml: ''},
  }));
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  document.body.innerHTML = '';
});

async function openSetup(): Promise<HTMLElement> {
  // A pointer click, which doesn't focus buttons in Safari
  document.querySelector<HTMLElement>('.auth-method-setup-btn')!.click();
  await vi.waitFor(() => expect(document.activeElement?.tagName).toBe('H1'));
  return document.querySelector<HTMLElement>('.auth-method-close-btn')!;
}

it('returns focus to the Set up button when Cancel closes the setup', async () => {
  document.body.innerHTML = listing(setUpButton);
  new AuthMethodSetup();

  const cancel = await openSetup();
  cancel.focus();
  await userEvent.keyboard('{Enter}');

  await vi.waitFor(() =>
    expect(document.activeElement).toBe(
      document.querySelector('.auth-method-setup-btn')
    )
  );
  expect(document.querySelector('.slideout-container:not(.hidden)')).toBeNull();
});

it('focuses the method’s Actions button when Escape closes the setup after it succeeds', async () => {
  document.body.innerHTML = listing(setUpButton);
  const setup = new AuthMethodSetup();

  await openSetup();
  setup.refresh();
  await vi.waitFor(() =>
    expect(document.querySelector('.auth-method-setup-btn')).toBeNull()
  );
  await userEvent.keyboard('{Escape}');

  await vi.waitFor(() =>
    expect(document.activeElement?.getAttribute('aria-label')).toBe('Actions')
  );
});
