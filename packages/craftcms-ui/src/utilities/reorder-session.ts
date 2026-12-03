import {t} from './translate.js';
import type CraftReorderButton from '../components/reorder-button/reorder-button.js';

export interface ReorderSessionOptions {
  /** The item's reorder button. Keys go to it while the session runs. */
  button: CraftReorderButton;
  /** The item's index. */
  from: number;
  /** How many items the list has. */
  count: number;
  /** How many items move together, starting at `from`. Defaults to 1. */
  span?: number;
  /** The item's name, for announcements. */
  label: string;
  /**
   * Shows where the item would land: a gap counted from 0 (before the first
   * item) to `count` (after the last), or null while it would stay put.
   */
  onPreview: (gap: number | null) => void;
  /** Moves the item into `gap`. */
  onCommit: (gap: number) => void;
  /** Called once the session ends, however it ends. */
  onEnd?: () => void;
  announce: (message: string) => void;
}

/**
 * Moves a list item from the keyboard, one gap at a time.
 *
 * Started from the Move action of an item's `craft-reorder-button`. While it
 * runs, the arrow keys (and Home and End) pick a gap, Enter or Space drops the
 * item there, and Escape, or focus leaving the button, puts it back. The list
 * draws the gap the way it draws a pointer drag's, through `onPreview`, and
 * only moves the item on commit.
 */
export class ReorderSession {
  readonly #options: Required<Omit<ReorderSessionOptions, 'onEnd'>> &
    Pick<ReorderSessionOptions, 'onEnd'>;
  /** The chosen gap, or `from` while the item would stay put. */
  #gap: number;
  /** Activation keys pressed during the session, so stray keyups are ignored. */
  readonly #pressed = new Set<string>();
  #ended = false;

  constructor(options: ReorderSessionOptions) {
    this.#options = {span: 1, ...options};
    this.#gap = options.from;
  }

  start(): void {
    const {button} = this.#options;
    button.addEventListener('keydown', this.#onKeyDown, true);
    button.addEventListener('keyup', this.#onKeyUp, true);
    button.addEventListener('click', this.#onClick, true);
    button.addEventListener('focusout', this.#onFocusOut);
    button.moving = true;

    this.#options.onPreview(null);
    this.#options.announce(
      t(
        'Moving {name}, position {position} of {count}. Use the arrow keys to move it, Enter to drop it, or Escape to cancel.',
        {
          name: this.#options.label,
          position: this.#position(),
          count: this.#positions(),
        }
      )
    );
  }

  /** Puts the item back where it was. */
  cancel(): void {
    if (this.#end()) {
      this.#options.announce(
        t('Canceled moving {name}', {name: this.#options.label})
      );
    }
  }

  /** Drops the item into the chosen gap. */
  commit(): void {
    if (!this.#end()) {
      return;
    }

    const {from, label} = this.#options;
    if (this.#gap === from) {
      this.#options.announce(t('Canceled moving {name}', {name: label}));
      return;
    }

    this.#options.announce(
      t('Moved {name} to position {position}', {
        name: label,
        position: this.#position(),
      })
    );
    this.#options.onCommit(this.#gap);
  }

  /** How many places the item can be in. */
  #positions(): number {
    return this.#options.count - this.#options.span + 1;
  }

  /** The chosen place, counted from 1. */
  #position(): number {
    const {from, span} = this.#options;
    return (this.#gap > from ? this.#gap - span : this.#gap) + 1;
  }

  /** Steps to the next gap the item could land in, in either direction. */
  #step(direction: -1 | 1): void {
    const {from, span, count} = this.#options;
    let gap = this.#gap;

    if (gap === from) {
      gap = direction === 1 ? from + span + 1 : from - 1;
    } else {
      gap += direction;
      // Back into the item's own gaps, which all leave it where it is.
      if (gap >= from && gap <= from + span) {
        gap = from;
      }
    }

    this.#goTo(Math.max(0, Math.min(count, gap)));
  }

  #goTo(gap: number): void {
    const {from, span} = this.#options;
    if (gap >= from && gap <= from + span) {
      gap = from;
    }

    if (gap === this.#gap) {
      return;
    }

    this.#gap = gap;
    this.#options.onPreview(gap === from ? null : gap);
    this.#options.announce(
      t('Position {position} of {count}', {
        position: this.#position(),
        count: this.#positions(),
      })
    );
  }

  #isRtl(): boolean {
    return getComputedStyle(this.#options.button).direction === 'rtl';
  }

  #onKeyDown = (event: KeyboardEvent): void => {
    const rtl = this.#isRtl();
    let handled = true;

    switch (event.key) {
      case 'ArrowUp':
        this.#step(-1);
        break;
      case 'ArrowDown':
        this.#step(1);
        break;
      case 'ArrowLeft':
        this.#step(rtl ? 1 : -1);
        break;
      case 'ArrowRight':
        this.#step(rtl ? -1 : 1);
        break;
      case 'Home':
        this.#goTo(0);
        break;
      case 'End':
        this.#goTo(this.#options.count);
        break;
      case 'Enter':
      case ' ':
        this.#pressed.add(event.key);
        break;
      case 'Escape':
        this.cancel();
        break;
      default:
        handled = false;
    }

    if (handled) {
      // The button would otherwise press, or open its menu, and the page
      // would scroll.
      event.preventDefault();
      event.stopPropagation();
    }
  };

  /**
   * Drops on the activation key's release, so the release can't also press
   * the button. A release whose press came before the session, such as the
   * Enter that chose Move from the menu, is only swallowed.
   */
  #onKeyUp = (event: KeyboardEvent): void => {
    if (event.key !== 'Enter' && event.key !== ' ') {
      return;
    }

    event.preventDefault();
    event.stopPropagation();

    if (this.#pressed.has(event.key)) {
      this.commit();
    }
  };

  /** A click on the button drops the item too, rather than opening the menu. */
  #onClick = (event: MouseEvent): void => {
    event.preventDefault();
    event.stopPropagation();
    this.commit();
  };

  #onFocusOut = (event: FocusEvent): void => {
    const to = event.relatedTarget;
    if (to instanceof Node && this.#options.button.contains(to)) {
      return;
    }

    this.cancel();
  };

  /** Ends the session. Returns false if it had already ended. */
  #end(): boolean {
    if (this.#ended) {
      return false;
    }

    this.#ended = true;
    const {button} = this.#options;
    button.removeEventListener('keydown', this.#onKeyDown, true);
    button.removeEventListener('keyup', this.#onKeyUp, true);
    button.removeEventListener('click', this.#onClick, true);
    button.removeEventListener('focusout', this.#onFocusOut);
    button.moving = false;
    this.#options.onPreview(null);
    this.#options.onEnd?.();

    return true;
  }
}
