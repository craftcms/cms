import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {computeAccessibleName} from 'dom-accessibility-api';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {elevatedSessionManager} from '@/modules/auth/elevated-session/manager';
import {standInCheckVisibility} from '@/test/check-visibility';
import {AuthMethodSetup} from './auth-method-setup';

standInCheckVisibility();

afterEach(() => {
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it('replaces the method listing with the refreshed one', async () => {
  document.body.innerHTML = `
    <div id="auth-method-setup">
      <div class="auth-method" data-method="totp"><button class="auth-method-setup-btn">Set up</button></div>
    </div>`;
  vi.spyOn(actionClient, 'post').mockResolvedValue({
    data: {
      html: `<div id="auth-method-setup">
        <div class="auth-method" data-method="totp"><button class="auth-method-setup-btn">Remove</button></div>
        <div class="auth-method" data-method="webauthn"><button class="auth-method-setup-btn">Set up</button></div>
      </div>`,
      headHtml: '',
      bodyHtml: '',
    },
  });
  const onRefresh = vi.fn();
  const setup = new AuthMethodSetup({onRefresh});

  await setup.refresh();
  expect(onRefresh).toHaveBeenCalled();

  const container = document.getElementById('auth-method-setup')!;
  expect(
    Array.from(container.children).map((el) => el.getAttribute('data-method'))
  ).toEqual(['totp', 'webauthn']);
  expect(container.textContent).toContain('Remove');
  expect(Object.keys(setup.methodListings!)).toEqual(['totp', 'webauthn']);
});

describe('focus when the setup slideout closes', () => {
  const setupListing = `
    <div id="auth-method-setup">
      <div class="auth-method" data-method="totp">
        <h3>Authenticator App</h3>
        <craft-button role="button" tabindex="0" class="auth-method-setup-btn">Set up</craft-button>
      </div>
    </div>`;

  // The listing once the method is active: "Set up" is gone, and an Actions
  // menu, named by its tooltip, takes its place.
  const activeListing = `
    <div id="auth-method-setup">
      <div class="auth-method" data-method="totp" data-active>
        <h3>Authenticator App</h3>
        <craft-action-menu>
          <craft-button slot="invoker" role="button" tabindex="0" aria-labelledby="totp-actions-tip"></craft-button>
        </craft-action-menu>
        <span id="totp-actions-tip">Actions</span>
      </div>
    </div>`;

  /**
   * Opens the method's setup slideout from its "Set up" button, as a click
   * does. `listingHtml` is what the next listing refresh returns.
   */
  async function openSetup(listingHtml: Promise<string>) {
    vi.stubGlobal('Craft', {slideoutPosition: 'end'});
    document.body.innerHTML = setupListing;
    vi.spyOn(elevatedSessionManager, 'require').mockResolvedValue(true);
    vi.spyOn(actionClient, 'post').mockImplementation(async (action) => {
      if (action === 'auth/method-setup-html') {
        return {
          data: {
            methodName: 'Authenticator App',
            html: '<h1>Authenticator App Setup</h1>',
            containerId: 'totp-setup',
            headHtml: '',
            bodyHtml: '',
          },
        } as never;
      }
      return {
        data: {html: await listingHtml, headHtml: '', bodyHtml: ''},
      } as never;
    });

    const setup = new AuthMethodSetup();
    document.querySelector<HTMLElement>('.auth-method-setup-btn')!.focus();
    setup.showSetupSlideout('totp');
    const closeButton = await vi.waitFor(() => {
      const button = document.querySelector<HTMLElement>(
        '.auth-method-close-btn'
      );
      expect(button).not.toBeNull();
      return button!;
    });
    return {setup, closeButton};
  }

  /** The element holding focus, through shadow roots. */
  function focused(): Element | null {
    let active = document.activeElement;
    while (active?.shadowRoot?.activeElement) {
      active = active.shadowRoot.activeElement;
    }
    return active;
  }

  it('moves to the Actions button that replaced "Set up" after a successful setup', async () => {
    const {setup, closeButton} = await openSetup(
      Promise.resolve(activeListing)
    );

    // A completed setup refreshes the listing, as the setup screens do.
    await setup.refresh();
    closeButton.click();

    await vi.waitFor(() =>
      expect(focused()?.getAttribute('slot')).toBe('invoker')
    );
    expect(computeAccessibleName(focused()!)).toBe('Actions');
  });

  it('waits for a refresh still in progress before moving focus', async () => {
    let finishRefresh!: (html: string) => void;
    const {setup, closeButton} = await openSetup(
      new Promise((resolve) => (finishRefresh = resolve))
    );

    const refreshed = setup.refresh();
    closeButton.click();
    finishRefresh(activeListing);
    await refreshed;

    await vi.waitFor(() =>
      expect(computeAccessibleName(focused()!)).toBe('Actions')
    );
  });

  it('returns to "Set up" when the setup was cancelled', async () => {
    const {closeButton} = await openSetup(Promise.resolve(setupListing));

    closeButton.click();

    await vi.waitFor(() =>
      expect(focused()?.textContent?.trim()).toBe('Set up')
    );
  });
});
