import {css, html, LitElement, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';
import {
  ChoiceInput,
  choiceInputStyles,
  choiceRowStyles,
} from '@src/mixins/ChoiceInput';

/**
 * @summary One option within a `craft-radio-group`. A radio outside a group
 * has nothing to be exclusive against, so it is always used in one.
 *
 * Like `craft-checkbox`, the native radio in its light DOM holds the state
 * and fires the events, and a server-rendered input keeps its `checked`,
 * `disabled`, `name` and `value`.
 *
 * In a `craft-radio-group` with `appearance="buttons"` or `"button-group"`,
 * it's drawn as a button, with the native input stretched transparently over
 * it. The input still takes the clicks, focus and keyboard, so it stays a
 * radio.
 *
 * With `appearance="cards"` or `"card-group"`, it's drawn as a card: its
 * `icon` drawn large in a button-like box, with the label below the box. The
 * native input is stretched over the whole card in the same way.
 *
 * @slot label - The option's label, as an alternative to the `label`
 *   attribute.
 * @slot help-text - Guidance shown below the label. A button or card is one
 *   target with no room below its label, so there it's neither shown nor part
 *   of the input's description.
 * @slot icon - An icon or illustration of the option, such as an `<img>` with
 *   an empty `alt`, since the label already names the option. Shown before the
 *   label, and drawn large above it on a card.
 *
 * @csspart icon - The wrapper around the icon, which is the box on a card.
 *
 * @fires {Event} input - When the user selects it.
 * @fires {Event} change - When the user selects it.
 */
export default class CraftRadio extends ChoiceInput(LitElement) {
  /** Set by `craft-radio-group` when it draws the radio as a button. */
  @property({type: Boolean, attribute: 'data-button'})
  private _drawnAsButton = false;

  /** Set by `craft-radio-group` when it draws the radio as a card. */
  @property({type: Boolean, attribute: 'data-card'})
  private _drawnAsCard = false;

  /** The native radio, unless the markup brings its own. */
  override get slots() {
    return {
      ...super.slots,
      input: () => {
        const input = document.createElement('input');
        input.type = 'radio';
        return input;
      },
    };
  }

  override render() {
    return html`<slot name="input"></slot>
      <div class="choice-field__icon" part="icon">
        <slot name="icon"></slot>
      </div>
      <div class="choice-field__label">
        <slot name="label"></slot>
      </div>
      <small class="choice-field__help-text">
        <slot name="help-text"></slot>
      </small>`;
  }

  static override get styles() {
    return [
      ...choiceInputStyles,
      choiceRowStyles,
      css`
        /*
         * Laid out like a checkbox. Margins rather than a column gap, so a
         * missing icon leaves no space.
         */
        :host(:not([label-sr-only], [data-button], [data-card])) {
          display: grid;
          grid-template-areas: 'input icon label' '. . help-text';
          grid-template-columns: auto auto minmax(0, 1fr);

          .choice-field__label {
            grid-area: label;
            margin-inline-start: var(--c-spacing-md);
          }

          .choice-field__help-text {
            grid-area: help-text;
            margin-inline-start: var(--c-spacing-md);
          }

          slot[name='icon'] {
            grid-area: icon;
          }

          ::slotted([slot='icon']) {
            margin-inline-start: var(--c-spacing-md);
          }
        }

        /* Without a box of its own, an empty icon slot takes up no space. */
        .choice-field__icon {
          display: contents;
        }

        :host([data-card]) {
          --_radius: var(--c-radius-lg);
          --_padding: calc(var(--c-spacing) * 3);
          position: relative;
          display: grid;
          grid-template-columns: minmax(0, 1fr);
          justify-items: center;
          align-content: start;
          gap: var(--c-spacing-xs);
          min-inline-size: var(--c-radio-card-min-size);
          text-align: center;
        }

        :host([data-card]) .choice-field__icon {
          display: grid;
          place-items: center;
          box-sizing: border-box;
          inline-size: 100%;
          padding: var(--_padding);
          border: 1px solid var(--c-form-control-border-color);
          background-color: transparent;
        }

        :host([data-card]:not([data-card-start])) {
          margin-inline-start: -1px;
        }

        :host([data-card]:not([data-card-start])) .choice-field__icon {
          border-inline-start-color: var(--c-color-neutral-border-quiet);
        }

        :host([data-card]:not([data-card-end])) .choice-field__icon {
          border-inline-end-color: var(--c-color-neutral-border-quiet);
        }

        :host([data-card][data-card-start]) .choice-field__icon {
          border-start-start-radius: var(--_radius);
          border-end-start-radius: var(--_radius);
        }

        :host([data-card][data-card-end]) .choice-field__icon {
          border-start-end-radius: var(--_radius);
          border-end-end-radius: var(--_radius);
        }

        :host([data-card]) .choice-field__label {
          font-size: var(--c-text-sm);
          color: var(--c-text-quiet);
        }

        :host([data-card]) .choice-field__help-text {
          display: none;
        }

        @media (hover: hover) {
          :host([data-card]:not([checked]):not([disabled]):hover) {
            z-index: 1;
          }

          :host([data-card]:not([checked]):not([disabled]):hover)
            .choice-field__icon {
            background-color: var(--c-color-neutral-fill-quiet);
          }
        }

        :host([data-card][checked]) {
          z-index: 1;
        }

        :host([data-card][checked]) .choice-field__icon {
          padding: calc(var(--_padding) - 1px);
          border: 2px solid var(--c-color-accent-border-normal);
          background-color: var(--c-color-accent-fill-quiet);
        }

        :host([data-card][checked]) .choice-field__label {
          color: var(--c-text-default);
          font-weight: bold;
        }

        :host([data-card][focused-visible]) {
          z-index: 2;
        }

        :host([data-card][focused-visible]) .choice-field__icon {
          outline: var(--c-focus-outline-width) var(--c-focus-outline-style)
            var(--c-color-focus-outline);
          outline-offset: 1px;
        }

        :host([data-card][disabled]) {
          opacity: 0.5;
        }

        @media (forced-colors: active) {
          :host([data-card]) .choice-field__icon {
            border-color: ButtonBorder;
          }

          :host([data-card][checked]) .choice-field__icon {
            border-color: Highlight;
          }

          :host([data-card][checked]) .choice-field__label {
            color: CanvasText;
          }
        }

        :host([data-button]) {
          --_radius: var(--c-button-radius, var(--c-form-control-radius));
          position: relative;
          display: inline-flex;
          flex-wrap: nowrap;
          align-items: center;
          justify-content: center;
          gap: 0;
          box-sizing: border-box;
          min-height: var(--c-size-control-md);
          min-width: var(--c-size-control-md);
          padding-inline: var(--c-form-control-spacing-inline);
          border: 1px solid var(--c-form-control-border-color);
          border-radius: 0;
          background-color: transparent;
          color: var(--c-color-neutral-on-quiet);
          white-space: nowrap;
        }

        :host([data-button]:not([data-button-start])) {
          margin-inline-start: -1px;
          border-inline-start-color: var(--c-color-neutral-border-quiet);
        }

        :host([data-button]:not([data-button-end])) {
          border-inline-end-color: var(--c-color-neutral-border-quiet);
        }

        :host([data-button][data-button-start]) {
          border-start-start-radius: var(--_radius);
          border-end-start-radius: var(--_radius);
        }

        :host([data-button][data-button-end]) {
          border-start-end-radius: var(--_radius);
          border-end-end-radius: var(--_radius);
        }

        :host([data-button][data-icon-only]) {
          padding-inline: 0;
          aspect-ratio: 1;
        }

        :host([data-button]) .choice-field__help-text {
          display: none;
        }

        @media (hover: hover) {
          :host([data-button]:not([checked]):not([disabled]):hover) {
            z-index: 1;
            background-color: color-mix(
              in oklab,
              var(--c-color-neutral-fill-quiet),
              var(--c-color-mix-hover)
            );
          }
        }

        :host([data-button][checked]) {
          z-index: 1;
          background-color: var(--c-color-neutral-fill-loud);
          border-color: var(--c-color-neutral-border-loud);
          color: var(--c-color-neutral-on-loud);
        }

        :host([data-button][focused-visible]) {
          z-index: 2;
        }

        :host([data-button][disabled]) {
          opacity: 0.5;
        }

        @media (forced-colors: active) {
          :host([data-button]) {
            border-color: ButtonBorder;
          }

          :host([data-button][checked]) {
            background-color: Highlight;
            border-color: Highlight;
            color: HighlightText;
          }
        }
      `,
    ];
  }

  override firstUpdated(changed: PropertyValues) {
    super.firstUpdated(changed);
    this.shadowRoot
      ?.querySelector('slot[name="label"]')
      ?.addEventListener('slotchange', this._syncIconOnly);
    this._syncIconOnly();
  }

  override updated(changed: PropertyValues) {
    super.updated(changed);

    if (changed.has('_drawnAsButton') || changed.has('_drawnAsCard')) {
      this._enhanceLightDomA11y();
    }
  }

  /** Leaves help text out of the description while it's hidden. */
  protected override _enhanceLightDomA11y(): void {
    super._enhanceLightDomA11y();

    const helpText = this._helpTextNode;
    if (helpText && (this._drawnAsButton || this._drawnAsCard)) {
      this.removeFromAriaDescribedBy(helpText);
    }
  }

  /**
   * Marks a radio whose label has no text, such as a labeled `craft-icon`, so
   * it draws a square button.
   */
  private _syncIconOnly = () => {
    const label = this.querySelector(':scope > [slot="label"]');
    this.toggleAttribute('data-icon-only', !label?.textContent?.trim());
  };
}

if (!customElements.get('craft-radio')) {
  customElements.define('craft-radio', CraftRadio);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-radio': CraftRadio;
  }
}
