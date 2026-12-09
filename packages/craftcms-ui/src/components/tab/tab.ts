import type {CSSResultGroup} from 'lit';
import {html, LitElement, nothing} from 'lit';
import {property} from 'lit/decorators.js';
import {LightDomController} from '@src/controllers/LightDomController';
import {t} from '@src/utilities/translate';
import '../icon/icon.js';
import hostStyles from '@src/styles/host.styles.js';
import styles from './tab.styles.js';

/**
 * @summary A single trigger within a `<craft-tabs>` strip. Goes in the `tab`
 * slot, paired by document order with the panel at the same position.
 *
 *     <craft-tab slot="tab">Content</craft-tab>
 *
 * Deliberately thin: `<craft-tabs>` owns the accessibility
 * contract, assigning this element its `id`, `role="tab"`, `aria-controls`,
 * `aria-selected`, and `tabindex`, and toggling the `selected` attribute. The
 * only state this component owns is `disabled` and `has-errors`.
 *
 * @slot - The tab's label. Any inline content; keep it short enough to sit in
 *   a strip.
 * @slot prefix - Content before the label, such as an icon.
 * @slot suffix - Content after the label. Give an icon a `label` so its
 *   meaning is announced. A tab with `has-errors` shows its own error icon
 *   before it.
 *
 * @cssproperty --c-tab-text-errors - Label color while `has-errors` is set.
 *   Defaults to `--c-color-danger-on-quiet`.
 *
 * @cssproperty --c-tab-padding-inline - Inline padding. Defaults to `0`;
 *   `<craft-tabs>` sets it to `--c-spacing-md`, to leave room beside each
 *   label for its hover fill.
 * @cssproperty --c-tab-padding-block - Block padding. Defaults to `0.5em`, so
 *   the tab scales with whatever font size it inherits — which is how
 *   `<craft-tabs size>` resizes its tabs without touching them.
 * @cssproperty --c-tab-indicator-fill-active - Color of the selected indicator.
 *   Defaults to `--c-color-accent-fill-loud`.
 * @cssproperty --c-tab-font-weight-active - Label weight while selected.
 *   Defaults to `--font-weight-semibold`.
 * @cssproperty --c-tab-fill-hover - Fill behind the label of a hovered
 *   tab that isn't selected. Defaults to `--c-color-mix-hover` over
 *   transparent, the same tint as a plain button's hover.
 * @cssproperty --c-tab-fill-block-size - Height of the hover fill behind a
 *   one-line label, centered in the tab; it grows a line at a time as the
 *   label wraps. Defaults to `30em / 14`: a main nav item's 30px at the base
 *   text size, scaling with the tab's font size.
 * @cssproperty --c-tab-text-disabled - Label color while disabled. Defaults to
 *   `--c-status-disabled-text`.
 * @cssproperty --c-tab-indicator-inset-block-start - Indicator geometry. Set
 *   by `<craft-tabs>` per `placement`; override to reposition the indicator.
 * @cssproperty --c-tab-indicator-inset-block-end - See above.
 * @cssproperty --c-tab-indicator-inset-inline-start - See above.
 * @cssproperty --c-tab-indicator-inset-inline-end - See above.
 * @cssproperty --c-tab-indicator-block-size - See above.
 * @cssproperty --c-tab-indicator-inline-size - See above. On the block
 *   placements the indicator is inset by `--c-tab-padding-inline`, so it spans
 *   the label.
 */
export default class CraftTab extends LitElement {
  static override styles: CSSResultGroup = [hostStyles, styles];

  /**
   * Whether the tab can be selected. Disabled tabs are skipped by the strip's
   * arrow-key navigation, and the styles below drop them out of hit-testing so
   * a click can't reach the handler `<craft-tabs>` binds.
   */
  @property({type: Boolean, reflect: true}) disabled = false;

  /**
   * The `id` of a panel living elsewhere in the document, for strips whose
   * panels can't be slotted alongside their tabs — a server-rendered field
   * layout, say, where the tab bar sits in the page header and the sections
   * are inside a pane. Setting this on every tab in a strip switches
   * `<craft-tabs>` into external-panel mode; see its docs.
   */
  @property({reflect: true}) controls: string | null = null;

  /**
   * Whether the tab's panel has errors, which colors the tab as a field with
   * errors is, and adds an error icon named “Errors” after the label, so it
   * isn't told by color alone.
   */
  @property({type: Boolean, reflect: true, attribute: 'has-errors'})
  hasErrors = false;

  /**
   * Whether this is the strip's selected tab.
   *
   * Read-only by design, and intentionally *not* a reactive property: the
   * `selected` attribute is written directly by `<craft-tabs>`, so declaring
   * it reactive here would let a stale property value reflect back over what
   * the strip set. To change the selection, set `selectedIndex` on the strip.
   */
  get selected(): boolean {
    return this.hasAttribute('selected');
  }

  /** Keeps `data-text` in sync with the label. */
  private _lightDom = new LightDomController(this, {characterData: true});

  override render() {
    return html`<slot name="prefix" class="tab__prefix"></slot
      ><span class="tab__label" data-text="${this.textContent?.trim() ?? ''}"
        ><span class="tab__text"><slot></slot></span></span
      >${
        this.hasErrors
          ? html`<craft-icon
              class="tab__error"
              name="triangle-exclamation"
              label=${t('Errors')}
            ></craft-icon>`
          : nothing
      }<slot name="suffix" class="tab__suffix"></slot>`;
  }
}

if (!customElements.get('craft-tab')) {
  customElements.define('craft-tab', CraftTab);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-tab': CraftTab;
  }
}
