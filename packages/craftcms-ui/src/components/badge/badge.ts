import {html, LitElement, nothing} from 'lit';
import {property, state} from 'lit/decorators.js';
import type {CSSResultGroup, PropertyValues} from 'lit';
import styles from './badge.styles.js';
import {Color, type ColorValue} from '@src/constants/colors';
import {
  statusVariant,
  type StatusFillValue,
  type StatusShape,
} from '@src/constants/statuses';
import '../indicator/indicator.js';
import {classMap} from 'lit/directives/class-map.js';
import {Size, type SizeValue} from '@src/constants/size';
import type {Variant} from '@src/constants/variants';

/**
 * @summary A colored status pill: a `<craft-indicator>` dot (by default)
 * followed by a label. `fill` sets the badge color from the shared `Color`
 * palette — the surface renders in the quiet tone of that color and the
 * indicator in the loud tone. A status `fill` (`live`, `pending`, …) draws the
 * dot in the status's colors and the pill in the variant that shares them.
 *
 * @slot - The label content shown after the indicator.
 * @slot prefix - The leading content; defaults to a `<craft-indicator>` whose
 * fill is derived from `fill`.
 * @slot suffix - The trailing content.
 *
 * @csspart badge - The badge wrapper.
 * @csspart prefix - The leading slot, rendered before the label.
 * @csspart indicator - The default indicator shown in the prefix slot.
 * @csspart suffix - The trailing slot, rendered after the label.
 *
 * @cssproperty --c-badge-height - The height of a badge with a label. Defaults
 *   to 24px, or 16px at the `small` size.
 * @cssproperty --c-badge-icon-color - The color of `<craft-icon>`s slotted
 *   into a neutral badge. Defaults to the badge's text color, and to white in
 *   the dark theme and in black badges. Tinted badges' icons take their tint.
 *
 * @since 1.0
 */
export default class CraftBadge extends LitElement {
  static override styles: CSSResultGroup = [styles];

  /**
   * The badge color — a color value from `Color` (e.g. `red`, `emerald`), or a
   * status from `statusFill()`.
   */
  @property({reflect: true}) fill:
    | ColorValue
    | StatusFillValue
    | typeof Variant.Warning = Color.Gray;

  /**
   * The shape of the default indicator when the user's "Use shapes to
   * represent statuses" preference is on. See `craft-indicator`'s `shape`.
   */
  @property({reflect: true}) shape: StatusShape = 'circle';

  /** Leaves out the prefix region, default indicator included. */
  @property({attribute: 'no-prefix', type: Boolean}) noPrefix: boolean = false;

  /**
   * The badge's scale: `small`, `medium` (the default), or `large`. A labeled
   * badge is as tall as a small control, or as an extra-small one (and a
   * checkbox) when `small`.
   */
  @property() size: SizeValue = Size.Medium;

  /**
   * Whether the default slot holds a label, as opposed to the badge being a
   * bare indicator. A labeled badge takes a control's height, so it lines up
   * with the buttons and inputs it sits beside.
   */
  @state() private hasLabel = false;

  /** Whether the label is plain text, which can be trimmed to its capitals. */
  @state() private hasTextLabel = false;

  /** Whether anything is slotted into `suffix`. */
  @state() private hasSuffix = false;

  /**
   * Watches the light DOM for what the label and suffix slots would hold. They
   * aren't rendered while empty, so there's no slot to fire `slotchange`.
   */
  private readonly contentObserver = new MutationObserver(() =>
    this.readContent()
  );

  /**
   * Read before the first render, so an empty region never renders and a
   * labeled badge never renders a frame at the wrong height.
   */
  override connectedCallback(): void {
    super.connectedCallback();
    this.readContent();
    this.contentObserver.observe(this, {
      childList: true,
      characterData: true,
      subtree: true,
      attributes: true,
      attributeFilter: ['slot'],
    });
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();
    this.contentObserver.disconnect();
  }

  private readContent(): void {
    const children = [...this.childNodes];

    this.hasLabel = children.some(
      (node) =>
        (node instanceof Element && !node.hasAttribute('slot')) ||
        (node.nodeType === Node.TEXT_NODE && node.textContent!.trim() !== '')
    );
    this.hasTextLabel =
      this.hasLabel &&
      !children.some((node) => node instanceof Element && !node.slot);
    this.hasSuffix = children.some(
      (node) => node instanceof Element && node.slot === 'suffix'
    );
  }

  protected override willUpdate(changed: PropertyValues<this>): void {
    // Set the colorable context from `fill` so the badge's own surface/border/
    // text colors (which read --c-color-*) reflect the chosen color.
    if (changed.has('fill')) {
      this.dataset.color = statusVariant(this.fill) ?? this.fill;
    }
  }

  override render() {
    return html`
      <span
        part="badge"
        class="${classMap({
          badge: true,
          'badge--small': this.size === Size.Small,
          'badge--large': this.size === Size.Large,
          'badge--labeled': this.hasLabel,
        })}"
      >
        ${
          this.noPrefix
            ? nothing
            : html`<span class="badge__prefix">
                <slot name="prefix" part="prefix">
                  <craft-indicator
                    part="indicator"
                    fill="${this.fill}"
                    shape="${this.shape}"
                  ></craft-indicator>
                </slot>
              </span>`
        }
        ${
          this.hasLabel
            ? html`<slot
                class="${classMap({'badge__label--text': this.hasTextLabel})}"
              ></slot>`
            : nothing
        }
        ${
          this.hasSuffix
            ? html`<span class="badge__suffix">
                <slot name="suffix" part="suffix"></slot>
              </span>`
            : nothing
        }
      </span>
    `;
  }
}

if (!customElements.get('craft-badge')) {
  customElements.define('craft-badge', CraftBadge);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-badge': CraftBadge;
  }
}
