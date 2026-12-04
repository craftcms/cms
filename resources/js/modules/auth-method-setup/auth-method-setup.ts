/**
 * AuthMethodSetup — manages the `#auth-method-setup` method listing (the
 * user security screen and the 2FA setup screen): wires each method's Set up
 * button, opens the setup slideout behind an elevated-session check, and
 * refreshes the listing after a method is added or removed. See the module
 * README for usage.
 */

import {browserSupportsWebAuthn} from '@simplewebauthn/browser';
import {Base, type GarnishBaseSettings} from '@craftcms/garnish';
import {AuthMethodSetupSlideout} from './auth-method-setup-slideout';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {appendBodyHtml, appendHeadHtml} from '@craftcms/ui/utilities/dom';
import {ConfigService} from '@craftcms/ui/services/Config';
import {elevatedSessionManager} from '@/modules/auth/elevated-session/manager';
import {showError} from '@/modules/messages/messages';
import {announce} from '@/common/announcer';
import {initLegacyUi} from '@/common/craft/legacy-ui';

declare const Craft: any;

export interface AuthMethodSetupSettings extends GarnishBaseSettings {
  /** Called after {@link AuthMethodSetup.refresh} re-renders the listing. */
  onRefresh: () => void;
}

/**
 * Boots the auth-method listing at `#auth-method-setup`. Templates construct
 * it and keep the instance at `Craft.authMethodSetup` so the setup screens
 * can call {@link refresh} after completing a flow.
 *
 * @fires refresh - After the listing has been re-fetched and re-rendered.
 */
export class AuthMethodSetup extends Base<AuthMethodSetupSettings> {
  static defaults: AuthMethodSetupSettings = {
    onRefresh: () => {},
  };

  /** The setup slideout class (`Craft.AuthMethodSetup.Slideout`). */
  static Slideout = AuthMethodSetupSlideout;

  /** Method listing containers, keyed by their `data-method` attribute. */
  methodListings: Record<string, HTMLElement> | null = null;

  showingSlideout = false;

  /** The listing refresh in progress, if any. */
  #refreshing: Promise<void> | null = null;

  constructor(settings?: Partial<AuthMethodSetupSettings>) {
    super();
    if (new.target === AuthMethodSetup) {
      this.init(settings);
    }
  }

  init(settings?: Partial<AuthMethodSetupSettings>): void {
    this.setSettings(settings, AuthMethodSetup.defaults);
    this.initUi();

    // A method's menu posts its actions (e.g. Remove) without reloading the page
    this.addListener(
      document.getElementById('auth-method-setup'),
      'craft-state-change',
      (event) => {
        const {detail} = event as unknown as CustomEvent<{
          state: string;
          actionType?: string;
        }>;
        if (detail.state === 'success' && detail.actionType === 'http') {
          const method = (event.target as Element)
            .closest('.auth-method')
            ?.getAttribute('data-method');
          void this.refresh().then(() => {
            // The refresh replaced the menu's button, so after a removal
            // focus goes to the method's "Set up" button instead of the page
            if (method && document.activeElement === document.body) {
              this.focusMethod(method);
            }
          });
        }
      }
    );
  }

  initUi(): void {
    const listings: Record<string, HTMLElement> = Object.fromEntries(
      Array.from(
        document.querySelectorAll<HTMLElement>(
          '#auth-method-setup .auth-method'
        )
      ).map((container) => [container.getAttribute('data-method')!, container])
    );
    this.methodListings = listings;

    for (const container of Object.values(listings)) {
      this.initListing(container);
    }
  }

  initListing(container: HTMLElement): void {
    const setupBtn = container.querySelector('.auth-method-setup-btn');
    this.addListener(setupBtn, 'activate', () => {
      const method = container.getAttribute('data-method')!;
      this.showSetupSlideout(method);
    });
  }

  /**
   * Focuses the method's "Set up" button, or its Actions menu button once the
   * method is active.
   */
  focusMethod(method: string): void {
    this.methodListings?.[method]
      ?.querySelector<HTMLElement>(
        '.auth-method-setup-btn, craft-action-menu > [slot="invoker"]'
      )
      ?.focus();
  }

  /** @deprecated Use {@link focusMethod}. */
  focusMethodButton(method: string): void {
    this.focusMethod(method);
  }

  /**
   * After a completed setup, the refresh replaces the "Set up" button the
   * slideout would return focus to, so focus moves to the method's Actions
   * button instead of dropping to the page.
   */
  async #restoreFocus(method: string, setupBtn: Element): Promise<void> {
    // A failed refresh leaves the listing, and the "Set up" button, as it was
    await this.#refreshing?.catch(() => {});
    if (!setupBtn.isConnected) {
      this.focusMethod(method);
    }
  }

  /**
   * Fetch the method's setup screen and open it in an
   * {@link AuthMethodSetupSlideout}, behind an elevated-session requirement.
   */
  showSetupSlideout(method: string): void {
    if (this.showingSlideout) {
      return;
    }
    const button = this.methodListings![method]!.querySelector(
      '.auth-method-setup-btn'
    )!;
    if (button.classList.contains('loading')) {
      return;
    }

    button.classList.add('loading');
    announce(t('Loading'));

    void elevatedSessionManager
      .require({
        // Re-request an elevated session even if the user just logged in, so
        // they have the full elevated-session duration (capped at 5 minutes)
        // to complete the setup.
        minimumRemainingSeconds: Math.min(
          ConfigService.getInstance().get('elevatedSessionDuration', 300),
          300
        ),
      })
      .then((confirmed) => {
        if (!confirmed) {
          button.classList.remove('loading');
          return;
        }

        return actionClient
          .post('auth/method-setup-html', {method})
          .then(async ({data}: any) => {
            this.showingSlideout = true;
            const slideout = new AuthMethodSetupSlideout(data);
            slideout.on('close', () => {
              this.showingSlideout = false;
              void this.#restoreFocus(method, button);
            });
            await appendHeadHtml(data.headHtml);
            await appendBodyHtml(data.bodyHtml);
            this.addListener(
              slideout.container!.querySelector('.auth-method-close-btn'),
              'activate',
              () => {
                slideout.close();
              }
            );

            if (
              data.selectedMethod === 'craft\\auth\\passkeys\\type\\WebAuthn' &&
              browserSupportsWebAuthn()
            ) {
              new Craft.WebAuthnSetup(slideout, this.settings);
            }
          })
          .catch(({response}: any) => {
            showError(response.data.message);
          })
          .finally(() => {
            button.classList.remove('loading');
          });
      });
  }

  /** Re-fetch and re-render the method listing, then re-wire it. */
  refresh(): Promise<void> {
    const refreshing = actionClient
      .post('auth/method-listing-html')
      .then(async ({data}: any) => {
        // Release the outgoing listing's button listeners before replacing
        // the markup below.
        for (const container of Object.values(this.methodListings ?? {})) {
          this.removeAllListeners(
            container.querySelector('.auth-method-setup-btn')
          );
        }

        const container = document.getElementById('auth-method-setup');
        if (container) {
          const template = document.createElement('template');
          template.innerHTML = data.html;
          container.replaceChildren(
            ...Array.from(template.content.children).flatMap((element) =>
              Array.from(element.children)
            )
          );
          initLegacyUi(container);
        }
        await appendHeadHtml(data.headHtml);
        await appendBodyHtml(data.bodyHtml);
        this.initUi();
        this.settings!.onRefresh();
        this.trigger('refresh');
      })
      .finally(() => {
        if (this.#refreshing === refreshing) {
          this.#refreshing = null;
        }
      });
    this.#refreshing = refreshing;
    return refreshing;
  }
}

export default AuthMethodSetup;
