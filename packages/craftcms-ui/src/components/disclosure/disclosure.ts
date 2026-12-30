import {css, html, LitElement, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';
import type {WindowWithCraft} from '@src/types/globals';
import {uniqueId} from '@src/utilities/unique-id.js';
import CraftButton from '../button/button.js';

const CHEVRONS = [
  'chevron-down',
  'chevron-up',
  'chevron-right',
  'chevron-left',
];

/**
 * @summary A trigger that shows and hides content, in either of two modes:
 *
 * **Slotted (collapsible) mode** — a `slot="invoker"` trigger and
 * `slot="content"` collapsible content. Without a
 * slotted invoker, renders a default one from the `label` attribute:
 *
 *     <craft-button type="button" variant="plain" flush icon="chevron-right" icon-position="suffix">${label}</craft-button>
 *
 * The chevron trails the label, and points toward the end of the line while
 * the disclosure is closed (right, or left in right-to-left text) and down
 * while it's open. A slotted `craft-button` invoker with a chevron `icon`
 * follows along, its chevron moved to its suffix.
 *
 * Set `heading-level` to put the default invoker in a heading, which stacked
 * disclosures need to be an accordion. A slotted heading works too: the first
 * button in it is the trigger.
 *
 * A `slot="summary"` element shows under the invoker while the content is
 * hidden, and describes the trigger.
 *
 * By default the content hangs off a hairline at the disclosure's start edge.
 * Set `appearance="plain"` to drop the hairline and indent.
 *
 * **External-target mode** — wraps a bare `button[type="button"]` whose
 * `aria-controls` names an element elsewhere in the document; toggling flips
 * that target's `data-state` between `expanded`/`collapsed` (the consumer
 * provides the CSS), mirrors `aria-expanded` on the button, and optionally
 * persists the state to a cookie (`cookie-name`). This is the contract of the
 * legacy `CraftDisclosure` element and `_includes/disclosure-toggle.twig`.
 * The mode is chosen automatically when such a button is present.
 *
 * @fires craft-show - The content was expanded, in either mode. Doesn't
 *   bubble, so listen on the disclosure itself.
 * @fires craft-hide - The content was collapsed, in either mode. Doesn't
 *   bubble, so listen on the disclosure itself.
 */
export default class CraftDisclosure extends LitElement {
  static override styles = css`
    :host {
      display: block;
    }

    ::slotted([slot='content']) {
      overflow: hidden;
      margin-block-start: var(--c-spacing-lg);
    }

    :host(:not([appearance='plain'])) ::slotted([slot='content']) {
      padding-inline-start: var(--c-spacing-lg);
      border-inline-start: 1px solid var(--c-color-neutral-border-quiet);
    }

    /* Flush with the disclosure's edges, so clipping would cut off focus rings. */
    :host([appearance='plain']) ::slotted([slot='content']) {
      overflow: visible;
    }

    /* Searchable content keeps its box while it's hidden, which mustn't take
       up any room. */
    :host([searchable]) ::slotted([slot='content'][hidden]) {
      margin: 0;
      padding: 0;
      border: 0;
    }

    :host([open]) ::slotted([slot='summary']) {
      display: none;
    }
  `;

  /** Whether the content is shown (slotted mode). */
  @property({type: Boolean, reflect: true}) open = false;

  /** Text for the default invoker button (slotted mode). */
  @property() label = '';

  /**
   * `line` hangs the content off a hairline at the disclosure's start edge;
   * `plain` drops the hairline and indent.
   */
  @property({reflect: true}) appearance: 'line' | 'plain' = 'line';

  /** Size of the default invoker. */
  @property({reflect: true}) size: 'xsmall' | 'small' | 'medium' | 'large' =
    'medium';

  /**
   * Puts the default invoker in a heading of this level, from 1 to 6 (slotted
   * mode). Read when the invoker is created.
   */
  @property({type: Number, attribute: 'heading-level'}) headingLevel:
    | number
    | null = null;

  /**
   * Lets the browser's find in page look through hidden content, and shows it
   * when there's a match (slotted mode). In browsers without
   * `hidden="until-found"`, hidden content isn't searched.
   */
  @property({type: Boolean, reflect: true}) searchable = false;

  /** External-target mode state. Reflected so consumers can set/read it. */
  @property({reflect: true}) state: string | null = null;

  /** Cookie to persist the external-target state under (external mode). */
  @property({attribute: 'cookie-name'}) cookieName: string | null = null;

  private __defaultInvoker: HTMLElement | null = null;

  /** The trigger the toggle listener is on (slotted mode). */
  private __boundTrigger: HTMLElement | null = null;

  private __externalTrigger: HTMLElement | null = null;

  private __externalExpanded = false;

  /**
   * The slotted-mode state last seen, so the first render, which only reports
   * the initial state, isn't announced as a change. `null` until then.
   */
  private __announcedOpened: boolean | null = null;

  /** Shows the content (slotted mode). */
  show() {
    this.open = true;
  }

  /** Hides the content (slotted mode). */
  hide() {
    this.open = false;
  }

  /** Flips the content between shown and hidden (slotted mode). */
  toggle = () => {
    this.open = !this.open;
  };

  private get __invoker(): HTMLElement | undefined {
    return this.__slotted('invoker');
  }

  /** The button that toggles the content: the invoker, or the one in it when it's a heading. */
  private get __trigger(): HTMLElement | undefined {
    const invoker = this.__invoker;

    return invoker instanceof HTMLHeadingElement
      ? (invoker.querySelector<HTMLElement>('button, craft-button') ??
          undefined)
      : invoker;
  }

  private get __content(): HTMLElement | undefined {
    return this.__slotted('content');
  }

  private __slotted(slot: string): HTMLElement | undefined {
    return Array.from(this.children).find(
      (child): child is HTMLElement =>
        child instanceof HTMLElement && child.slot === slot
    );
  }

  /** The external element named by the trigger's `aria-controls`. */
  private get __externalTarget(): HTMLElement | null {
    const targetSelector =
      this.__externalTrigger?.getAttribute('aria-controls');

    return targetSelector ? document.getElementById(targetSelector) : null;
  }

  override render() {
    return html`
      <slot name="invoker" @slotchange=${this.__onSlotChange}></slot>
      <slot name="summary" @slotchange=${this.__onSlotChange}></slot>
      <slot
        name="content"
        @slotchange=${this.__onSlotChange}
        @beforematch=${this.show}
      ></slot>
      <slot></slot>
    `;
  }

  override connectedCallback() {
    this.__externalTrigger = this.querySelector(
      ':scope > button[type="button"][aria-controls]:not([slot])'
    );

    super.connectedCallback();

    if (this.__externalTrigger) {
      this.__setupExternalMode();
    } else {
      this.__setupSlottedMode();
    }
  }

  override disconnectedCallback() {
    super.disconnectedCallback();
    this.__boundTrigger?.removeEventListener('click', this.toggle);
    this.__boundTrigger = null;

    if (this.__externalTrigger) {
      // Leave the target visible when the disclosure goes away (parity with
      // the legacy element).
      this.__handleExternalOpen();
      this.__externalTrigger.removeEventListener(
        'click',
        this.__toggleExternal
      );
    }
  }

  protected override updated(changedProperties: PropertyValues) {
    super.updated(changedProperties);

    if (changedProperties.has('label') && this.__defaultInvoker) {
      this.__defaultInvoker.textContent = this.label;
    }

    if (changedProperties.has('size') && this.__defaultInvoker) {
      this.__defaultInvoker.setAttribute('size', this.size);
    }

    if (
      (changedProperties.has('open') || changedProperties.has('searchable')) &&
      !this.__externalTrigger
    ) {
      this.__syncSlottedState();
      this.__syncInvokerChevron();
      this.__announceOpenedChange();
    }

    if (changedProperties.has('state') && this.__externalTrigger) {
      if (this.state === 'expanded') {
        this.__handleExternalOpen();
      } else if (this.state === 'collapsed') {
        this.__handleExternalClose();
      }
    }
  }

  /** Reports a slotted-mode change of `open` as the public events. */
  private __announceOpenedChange() {
    const opened = Boolean(this.open);
    const previous = this.__announcedOpened;
    this.__announcedOpened = opened;

    if (previous !== null && previous !== opened) {
      this.dispatchEvent(new CustomEvent(opened ? 'craft-show' : 'craft-hide'));
    }
  }

  /**
   * A framework can swap the slotted invoker or content after the disclosure
   * has connected, so each slot change wires up whatever is slotted now.
   */
  private __onSlotChange = () => {
    if (!this.__externalTrigger) {
      this.__setupSlottedMode();
    }
  };

  private __setupSlottedMode() {
    this.__ensureDefaultInvoker();

    const trigger = this.__trigger ?? null;
    const content = this.__content;

    if (content) {
      content.id ||= uniqueId('collapsible-content');
    }

    if (trigger !== this.__boundTrigger) {
      this.__boundTrigger?.removeEventListener('click', this.toggle);
      trigger?.addEventListener('click', this.toggle);
      this.__boundTrigger = trigger;
    }

    if (trigger && content) {
      trigger.setAttribute('aria-controls', content.id);
    }

    this.__syncSlottedState();
    this.__syncInvokerChevron();
  }

  private __syncSlottedState() {
    const open = Boolean(this.open);
    const trigger = this.__trigger;
    const content = this.__content;
    const summary = this.__slotted('summary');

    trigger?.setAttribute('aria-expanded', String(open));

    if (summary && trigger) {
      summary.id ||= uniqueId('disclosure-summary');

      // An open section's content says it all, so it isn't summarized. Other
      // descriptions the trigger has are left alone.
      const ids = (trigger.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter((id) => id && id !== summary.id);

      if (!open) {
        ids.push(summary.id);
      }

      if (ids.length) {
        trigger.setAttribute('aria-describedby', ids.join(' '));
      } else {
        trigger.removeAttribute('aria-describedby');
      }
    }

    if (!content) {
      return;
    }

    if (this.searchable && 'onbeforematch' in content) {
      content.style.removeProperty('display');

      if (open) {
        content.removeAttribute('hidden');
      } else {
        content.setAttribute('hidden', 'until-found');
      }
    } else {
      // Left from when it was searchable.
      if (content.getAttribute('hidden') === 'until-found') {
        content.removeAttribute('hidden');
      }

      content.style.setProperty('display', open ? '' : 'none');
    }
  }

  private __ensureDefaultInvoker() {
    if (this.__invoker) {
      return;
    }

    const button = document.createElement('craft-button');
    button.slot = 'invoker';
    button.setAttribute('type', 'button');
    button.setAttribute('variant', 'plain');
    button.setAttribute('flush', '');
    button.setAttribute('icon', 'chevron-right');
    button.setAttribute('icon-position', 'suffix');
    button.textContent = this.label;

    this.__defaultInvoker = button;

    if (!this.headingLevel) {
      this.prepend(button);

      return;
    }

    const level = Math.min(Math.max(Math.round(this.headingLevel), 1), 6);
    const heading = document.createElement(`h${level}`);
    heading.className = `cp-h${level}`;
    heading.slot = 'invoker';
    button.removeAttribute('slot');
    button.setAttribute('align', 'start');
    // Takes the heading's color, with hover and press fills tinted to match.
    button.toggleAttribute('inherit', true);
    // The whole heading is the target, and a long one wraps.
    heading.style.display = 'flex';
    button.style.cssText = 'flex: 1; text-align: start; white-space: normal;';
    heading.append(button);
    this.prepend(heading);
  }

  /**
   * Points a chevron invoker down while the content is open, and toward the
   * end of the line while it's closed, with the chevron trailing the label.
   * Uses the `icon` property rather than the attribute, since Vue sets the
   * property and `craft-button` doesn't reflect it.
   */
  private __syncInvokerChevron() {
    const invoker = this.__trigger;

    if (!(invoker instanceof CraftButton) || !invoker.icon) {
      return;
    }

    if (!CHEVRONS.includes(invoker.icon)) {
      return;
    }

    invoker.iconPosition = 'suffix';
    invoker.icon = this.open
      ? 'chevron-down'
      : // `:dir()` follows the `dir` attributes, so unlike the computed
        // `direction` it doesn't make the browser recalculate styles.
        this.matches(':dir(rtl)')
        ? 'chevron-left'
        : 'chevron-right';
  }

  private __setupExternalMode() {
    const trigger = this.__externalTrigger!;

    if (!this.__externalTarget) {
      console.error(
        `No target with id ${trigger.getAttribute(
          'aria-controls'
        )} found for disclosure.`,
        trigger
      );
      return;
    }

    trigger.addEventListener('click', this.__toggleExternal);

    // Default to expanded when no initial state was given; the state change
    // is applied by `updated()`.
    if (this.state !== 'expanded' && this.state !== 'collapsed') {
      this.state = 'expanded';
    }
  }

  private __toggleExternal = () => {
    this.state = this.__externalExpanded ? 'collapsed' : 'expanded';
  };

  private __handleExternalOpen() {
    this.__externalExpanded = true;
    this.__externalTrigger?.setAttribute('aria-expanded', 'true');
    this.dispatchEvent(new CustomEvent('craft-show'));

    const target = this.__externalTarget;
    if (target) {
      target.dataset.state = 'expanded';
    }

    this.__persistExternalState('expanded');
  }

  private __handleExternalClose() {
    this.__externalExpanded = false;
    this.__externalTrigger?.setAttribute('aria-expanded', 'false');
    this.dispatchEvent(new CustomEvent('craft-hide'));

    const target = this.__externalTarget;
    if (target) {
      target.dataset.state = 'collapsed';
    }

    this.__persistExternalState('collapsed');
  }

  private __persistExternalState(state: string) {
    if (this.cookieName) {
      (window as WindowWithCraft).Craft?.setCookie(this.cookieName, state);
    }
  }
}

if (!customElements.get('craft-disclosure')) {
  customElements.define('craft-disclosure', CraftDisclosure);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-disclosure': CraftDisclosure;
  }
}
