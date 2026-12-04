import {t} from '@craftcms/ui';
import {css, html, LitElement, nothing} from 'lit';
import {customElement, property, query} from 'lit/decorators.js';
import {
  getNotifications,
  markNotificationsRead,
  onNotificationsChange,
  setNotifications,
} from '../store';

import {badgeIndicatorCutoutStyles} from '@craftcms/ui/components/badge-indicator/badge-indicator';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/icon/icon';
import '@craftcms/ui/components/popover/popover';
import '@craftcms/ui/components/tooltip/tooltip';
import './cp-notification-list';

type NotificationData = CraftCms.Cms.Cp.Data.NotificationData;

@customElement('cp-notification-center')
class CpNotificationCenter extends LitElement {
  static override styles = css`
    :host {
      display: contents;
    }

    .notification-trigger {
      --c-icon-size: var(--cp-chrome-icon-size, 1em);
      position: relative;
      margin-inline: -7.25px;
    }

    .notification-trigger__icon {
      translate: 0 1.5px;
    }

    .notification-trigger__icon--indicated {
      --c-badge-indicator-cutout-x: calc(100% - 2px);
      --c-badge-indicator-cutout-y: -2px;
      ${badgeIndicatorCutoutStyles}
    }

    .notification-trigger__icon--indicated:dir(rtl) {
      --c-badge-indicator-cutout-x: 2px;
    }

    .notification-trigger__badge {
      position: absolute;
      inset-block-start: 0;
      inset-inline-end: 2px;
    }

    craft-popover::part(popup) {
      width: min(26rem, calc(100vw - 2rem));
      max-width: none;
      max-height: none;
      overflow: hidden;
      /* Edged like the content pane, with a ring rather than a border. The
         outline shows in forced colors, which drop the shadow. */
      border: none;
      outline: 1px solid transparent;
      box-shadow:
        0 0 0 1px var(--c-color-neutral-border-quiet),
        var(--c-shadow-overlay);
    }

    .notification-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 1rem;
      padding-block: 0.75rem;
      padding-inline: 1rem;
    }

    .notification-heading {
      margin: 0;
      font-size: var(--c-text-md);
      font-weight: var(--font-weight-semibold);
    }

    cp-notification-list {
      max-height: min(34rem, calc(100vh - 8rem));
      overflow-y: auto;
      border-block-start: 1px solid var(--c-color-neutral-border-quiet);
    }
  `;

  /**
   * Passed to the trigger button's `flush`, so its icon can line up with an
   * edge rather than its padding: `inline-end`, for one.
   */
  @property({reflect: true}) flush?: string;

  /** The page's notifications, which replace the shared ones. */
  @property({type: Array, attribute: false})
  set notifications(value: NotificationData[]) {
    setNotifications(value);
  }

  get notifications(): NotificationData[] {
    return getNotifications();
  }

  @query('craft-popover')
  private popoverElement?: HTMLElement & {hide(): Promise<void>};

  @query('.notification-heading')
  private headingElement?: HTMLElement;

  #stopListening?: () => void;

  override connectedCallback(): void {
    super.connectedCallback();
    this.#stopListening = onNotificationsChange(() => this.requestUpdate());
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();
    this.#stopListening?.();
  }

  get #unread(): NotificationData[] {
    return this.notifications.filter((notification) => notification.unread);
  }

  get #triggerLabel(): string {
    return this.#unread.length
      ? t('Notifications, {count} unread', {count: this.#unread.length})
      : t('Notifications');
  }

  async #markAllRead(): Promise<void> {
    const marking = markNotificationsRead(
      this.#unread.map((notification) => notification.id)
    );
    await this.updateComplete;
    this.headingElement?.focus();
    await marking;
  }

  protected override render() {
    if (!this.notifications.length) {
      return nothing;
    }

    return html`
      <craft-popover placement="bottom-end" .distance=${4}>
        <craft-button
          slot="invoker"
          id="notification-trigger"
          class="notification-trigger"
          type="button"
          size="small"
          variant="plain"
          flush=${this.flush ?? nothing}
          icon
        >
          <span slot="prefix">
            <craft-icon
              class="notification-trigger__icon ${
                this.#unread.length
                  ? 'notification-trigger__icon--indicated'
                  : ''
              }"
              name="bell"
            ></craft-icon>
            ${
              this.#unread.length
                ? html`
                    <craft-badge-indicator
                      class="notification-trigger__badge"
                    ></craft-badge-indicator>
                  `
                : nothing
            }
          </span>
        </craft-button>

        <div slot="content">
          <header class="notification-header">
            <h2 class="notification-heading" tabindex="-1">
              ${t('Notifications')}
            </h2>
            ${
              this.#unread.length
                ? html`
                    <craft-button
                      type="button"
                      size="small"
                      variant="link"
                      @click=${() => this.#markAllRead()}
                    >
                      ${t('Mark all as read')}
                    </craft-button>
                  `
                : nothing
            }
          </header>
          <cp-notification-list
            @cp-notification-navigate=${() => void this.popoverElement?.hide()}
          ></cp-notification-list>
        </div>
      </craft-popover>
      <!-- Labels the icon-only button, as the Search button's tooltip does. -->
      <craft-tooltip for="notification-trigger" invoker-relation="label">
        ${this.#triggerLabel}
      </craft-tooltip>
    `;
  }
}

export default CpNotificationCenter;
