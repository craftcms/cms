import {css, html, LitElement} from 'lit';

/**
 * @summary An icon beside text, centered on the text's first line however many
 * lines the text wraps to, and whatever the icon's size.
 *
 * Put it inside a heading or around one. Use Callout for a message that needs
 * a surface of its own.
 *
 * @slot icon - The icon, or anything that stands in for one, like a spinner.
 * @slot - The text.
 *
 * @csspart icon - The box around the icon, as tall as a line of text.
 * @csspart text - The box around the text.
 *
 * @cssproperty --c-icon-text-gap - Space between the icon and the text.
 * Defaults to `--c-spacing-sm`.
 */
export default class CraftIconText extends LitElement {
  static override styles = css`
    :host {
      display: flex;
      align-items: baseline;
      gap: var(--c-icon-text-gap, var(--c-spacing-md));
    }

    :host([hidden]) {
      display: none;
    }

    .icon {
      display: flex;
      flex: none;
      align-items: center;
      block-size: 1lh;
    }

    /* A line of text with no width, so the box shares the text's baseline
       rather than taking the icon's. */
    .icon::before {
      content: '\\200b';
    }

    .text {
      flex: 1;
      min-inline-size: 0;
      overflow-wrap: anywhere;
    }
  `;

  protected override render(): unknown {
    return html`
      <div class="icon" part="icon"><slot name="icon"></slot></div>
      <div class="text" part="text"><slot></slot></div>
    `;
  }
}

if (!customElements.get('craft-icon-text')) {
  customElements.define('craft-icon-text', CraftIconText);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-icon-text': CraftIconText;
  }
}
