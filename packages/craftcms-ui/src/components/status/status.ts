import {property} from 'lit/decorators.js';
import {css, type PropertyValues} from 'lit';
import CraftIndicator from '@src/components/indicator/indicator';
import {t} from '@src/utilities/translate';
import {statusShape, type StatusFillValue} from '@src/constants/statuses';
import {defaultMarkColor} from '@src/utilities/mark-color';

/**
 * @summary A colored dot standing for an object's state — an entry that is
 * live, a user that is disabled, a draft that is pending.
 *
 * A `craft-indicator` that only takes a status: it sets the dot's fill and
 * shape from `status`, and names it "Status: {status}".
 *
 * The dot carries no text. It is meant to sit beside the thing it describes,
 * in an index row or a chip, where the name is already present. Without text
 * beside it that names the state, the dot's shape and color are the only cue,
 * so it must reach 3:1 against what's behind it: see Accessibility in its docs,
 * or use `craft-badge`, which names the state in words.
 *
 * @cssproperty [--size=var(--c-size-icon-xs)] - The dot's diameter. Shared
 * with avatar, spinner, and indicator.
 */
export default class CraftStatus extends CraftIndicator {
  static override styles = [
    ...CraftIndicator.styles,
    css`
      /* A box of its own, unlike the indicator's, so it takes up space and
         aligns as a flex item. */
      :host {
        --_status-size: var(--size, var(--c-size-icon-xs));
        display: inline-flex;
      }
    `,
  ];

  /**
   * The state the dot stands for. Each renders in its own color, and with the
   * user's "Use shapes to represent statuses" preference on, `pending` is a
   * triangle and `expired` a square. Leaving it unset renders the neutral dot.
   */
  @property() status: StatusFillValue | null = null;

  protected override willUpdate(changed: PropertyValues<this>): void {
    if (changed.has('status')) {
      this.fill = this.status ?? defaultMarkColor;
      this.shape = statusShape(this.status);
    }

    super.willUpdate(changed);
  }

  protected override getLabel(): string | null {
    if (!this.label && this.status) {
      return t('Status: {status}', {status: this.status});
    }

    return this.label;
  }

  protected override getSize(): string {
    return 'var(--_status-size)';
  }
}

if (!customElements.get('craft-status')) {
  customElements.define('craft-status', CraftStatus);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-status': CraftStatus;
  }
}
