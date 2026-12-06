/**
 * AuthMethodSetup — manages the `#auth-method-setup` method listing (the
 * user security screen and the 2FA setup screen): wires each method's Set up
 * button, opens the setup slideout behind an elevated-session check, and
 * refreshes the listing after a method is added or removed. See the module
 * README for usage.
 */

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
          this.refresh();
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
   * Focus the method's button: its Set up button, or its Actions menu button
   * once the method is active.
   */
  focusMethodButton(method: string): void {
    this.methodListings![method]!.querySelector<HTMLElement>(
      'craft-button'
    )?.focus();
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
            // Have the slideout return focus to the method's current button.
            // The one that opened it may not have had focus (Safari doesn't
            // focus clicked buttons), and after a successful setup the
            // refreshed listing has replaced it.
            slideout.on('beforeClose', () => {
              slideout.setTriggerElement(
                this.methodListings![method]!.querySelector('craft-button')
              );
            });
            slideout.on('close', () => {
              this.showingSlideout = false;
            });
            await appendHeadHtml(data.headHtml);
            await appendBodyHtml(data.bodyHtml);
            this.addListener(
              slideout.container!.querySelector('.auth-method-close-btn'),
              'activate',
              () => slideout.close()
            );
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
  refresh(): void {
    void actionClient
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
      });
  }
}

export default AuthMethodSetup;
