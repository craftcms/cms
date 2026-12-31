import visuallyHiddenStyles from '@src/styles/visually-hidden.styles.js';
import {t} from '@src/utilities/translate';
import {css, html, LitElement} from 'lit';
import {property, query} from 'lit/decorators.js';

import '../button/button';
import '../icon/icon';
import '../tooltip/tooltip';
import type CraftTooltip from '../tooltip/tooltip';

/**
 * @summary A small "more info" button that reveals explanatory text in a
 * toggletip. Use it for a detail that helps but should not take up room beside
 * the thing it explains.
 *
 * It follows the toggletip in Heydon Pickering's Inclusive Components: the
 * text isn't part of the button's name or description, so a screen reader
 * hears it only when the button is pressed, from a status region. Pressing it
 * again while it's open announces the text again rather than closing it.
 *
 * Only one info icon is open at a time — opening one closes any other, so the
 * page never accumulates toggletips. Escape, a click outside the icon and its
 * bubble, and moving focus to another control close it.
 *
 * It opens on a press rather than hover, so the text is reachable without a
 * pointer and stays put long enough to read.
 *
 * @slot - The explanatory text shown in the toggletip.
 */
export default class CraftInfoIcon extends LitElement {
  static override styles = [
    visuallyHiddenStyles,
    css`
      :host {
        display: inline-flex;
      }

      craft-button {
        min-inline-size: var(--c-size-touch-target-sm);
        min-block-size: var(--c-size-touch-target-sm);
        cursor: help;
      }
    `,
  ];

  static #openInstance: CraftInfoIcon | null = null;

  /** How long the status region keeps the text, so browsing past it later doesn't find a stale copy. */
  static readonly announcementLifetime = 5000;

  /** Accessible name for the button that opens the toggletip. */
  @property() label = t('More Info');

  /** Name of the icon shown on the button. */
  @property() icon = 'circle-info';

  /** Prevents the toggletip from being opened. */
  @property({type: Boolean, reflect: true}) disabled = false;

  @query('craft-tooltip') protected tooltip!: CraftTooltip;

  @query('[role="status"]') protected statusRegion!: HTMLElement;

  @query('slot') protected contentSlot!: HTMLSlotElement;

  /** Fills or clears the status region. */
  #announcementTimer: ReturnType<typeof setTimeout> | undefined;

  #eventController = new AbortController();

  /** Listens for a click outside while the tooltip is open. */
  #outsideController: AbortController | null = null;

  #buttonId = `info-icon-${Math.random().toString(36).slice(2, 8)}`;

  override connectedCallback() {
    super.connectedCallback();

    // Recreate event controller if it was aborted
    if (this.#eventController.signal.aborted) {
      this.#eventController = new AbortController();
    }

    const {signal} = this.#eventController;

    // Inside a label, such as a checkbox's, pressing the icon would also
    // toggle the label's control.
    this.addEventListener(
      'click',
      (event) => {
        if (this.closest('label')) {
          event.preventDefault();
        }
      },
      {signal}
    );

    this.addEventListener(
      'craft-show',
      () => {
        if (
          CraftInfoIcon.#openInstance &&
          CraftInfoIcon.#openInstance !== this
        ) {
          const otherTooltip =
            CraftInfoIcon.#openInstance.renderRoot.querySelector<CraftTooltip>(
              'craft-tooltip'
            );
          otherTooltip?.hide();
        }
        CraftInfoIcon.#openInstance = this;
        this.#watchOutside();
      },
      {signal}
    );

    this.addEventListener(
      'craft-after-hide',
      () => {
        if (CraftInfoIcon.#openInstance === this) {
          CraftInfoIcon.#openInstance = null;
        }
        this.#outsideController?.abort();
        this.#outsideController = null;
        this.#clearAnnouncement();
      },
      {signal}
    );

    // Closes when focus moves to another control. Focus going nowhere, as
    // when the bubble itself is clicked, is left to the outside-click check.
    this.addEventListener(
      'focusout',
      (event) => {
        const next = event.relatedTarget;
        if (
          next instanceof Node &&
          !this.contains(next) &&
          !this.renderRoot.contains(next)
        ) {
          void this.tooltip?.hide();
        }
      },
      {signal}
    );
  }

  /**
   * Opens the toggletip, or keeps it open, and announces its text. A press
   * while it's open announces again instead of closing it: the button shows
   * the text, it doesn't switch it on and off.
   */
  #onPress = (): void => {
    if (this.disabled) {
      return;
    }

    void this.tooltip.show();
    this.#announce();

    // Safari doesn't focus a button when it's clicked. Focus it, so the
    // Escape pressed next reaches the toggletip rather than whatever holds it.
    const button = this.renderRoot.querySelector<HTMLElement>('craft-button');
    if (button && !button.matches(':focus-within')) {
      button.focus({preventScroll: true});
    }
  };

  /**
   * Empties the status region, then fills it a moment later, so the text is
   * announced even when it's the same as last time.
   */
  #announce(): void {
    this.#clearAnnouncement();
    this.#announcementTimer = setTimeout(() => {
      this.statusRegion.textContent = this.#text;
      this.#announcementTimer = setTimeout(
        () => this.#clearAnnouncement(),
        CraftInfoIcon.announcementLifetime
      );
    }, 100);
  }

  #clearAnnouncement(): void {
    clearTimeout(this.#announcementTimer);
    this.#announcementTimer = undefined;
    if (this.statusRegion) {
      this.statusRegion.textContent = '';
    }
  }

  /** The slotted text, without its markup. */
  get #text(): string {
    return (this.contentSlot?.assignedNodes({flatten: true}) ?? [])
      .map((node) => node.textContent ?? '')
      .join('')
      .replace(/\s+/g, ' ')
      .trim();
  }

  /** Hides the tooltip when the pointer goes down anywhere but on the icon or in its tooltip. */
  #watchOutside(): void {
    this.#outsideController?.abort();
    this.#outsideController = new AbortController();

    document.addEventListener(
      'pointerdown',
      (event) => {
        if (!event.composedPath().includes(this)) {
          void this.tooltip?.hide();
        }
      },
      {capture: true, signal: this.#outsideController.signal}
    );
  }

  override disconnectedCallback() {
    if (CraftInfoIcon.#openInstance === this) {
      CraftInfoIcon.#openInstance = null;
    }
    this.#outsideController?.abort();
    this.#outsideController = null;
    this.#clearAnnouncement();
    this.#eventController.abort();
    super.disconnectedCallback();
  }

  override render() {
    return html`
      <div class="cp-info-icon">
        <craft-button
          type="button"
          icon
          size="zero"
          variant="plain"
          id="${this.#buttonId}"
          ?disabled=${this.disabled}
          @click=${this.#onPress}
        >
          <craft-icon name="${this.icon}" label="${this.label}"></craft-icon>
        </craft-button>

        <craft-tooltip
          trigger="manual"
          invoker-relation="none"
          for="${this.#buttonId}"
          ><slot></slot
        ></craft-tooltip>

        <span role="status" class="cp-visually-hidden"></span>
      </div>
    `;
  }
}

if (!customElements.get('craft-info-icon')) {
  customElements.define('craft-info-icon', CraftInfoIcon);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-info-icon': CraftInfoIcon;
  }
}
