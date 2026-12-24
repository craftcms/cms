import {claimEscape} from './overlay-escape.js';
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
   * Makes the list a tree, such as a structure's rows. The left and right
   * arrow keys then change the item's level, rather than its place.
   */
  levels?: {
    /** The item's own level. */
    from: number;
    /**
     * The levels the item can take in `gap`, lowest first. Gaps with none are
     * skipped.
     */
    at: (gap: number) => number[];
  };
  /** Whether the item can land in `gap`. Gaps where it can't are skipped. */
  canLand?: (gap: number) => boolean;
  /**
   * Where `gap` puts the item, for lists split into several named ones, such
   * as groups. Announcements then name the list, and count positions within
   * it. Not for trees.
   */
  positionAt?: (gap: number) => {position: number; count: number; list: string};
  /**
   * Shows where the item would land: a gap counted from 0 (before the first
   * item) to `count` (after the last), or null while it would stay put. In a
   * tree, `level` is the level it would take there.
   */
  onPreview: (gap: number | null, level?: number) => void;
  /** Moves the item into `gap`, at `level` in a tree. */
  onCommit: (gap: number, level?: number) => void;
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
  readonly #options: Required<
    Omit<ReorderSessionOptions, 'onEnd' | 'levels' | 'canLand' | 'positionAt'>
  > &
    Pick<ReorderSessionOptions, 'onEnd' | 'levels' | 'canLand' | 'positionAt'>;
  /** The chosen gap, or `from` while the item would stay put. */
  #gap: number;
  /** The chosen level, in a tree. */
  #level: number | undefined;
  /** Activation keys pressed during the session, so stray keyups are ignored. */
  readonly #pressed = new Set<string>();
  #ended = false;

  constructor(options: ReorderSessionOptions) {
    this.#options = {span: 1, ...options};
    this.#gap = options.from;
    this.#level = options.levels?.from;
  }

  start(): void {
    const {button} = this.#options;
    button.addEventListener('keydown', this.#onKeyDown, true);
    button.addEventListener('keyup', this.#onKeyUp, true);
    button.addEventListener('click', this.#onClick, true);
    button.addEventListener('focusout', this.#onFocusOut);
    button.moving = true;

    this.#options.onPreview(null);
    const place = this.#place();
    this.#options.announce(
      place
        ? t(
            'Moving {name}, position {position} of {count} in {list}. Use the arrow keys to move it, Enter to drop it, or Escape to cancel.',
            {name: this.#options.label, ...place}
          )
        : this.#level === undefined
          ? t(
              'Moving {name}, position {position} of {count}. Use the arrow keys to move it, Enter to drop it, or Escape to cancel.',
              {
                name: this.#options.label,
                position: this.#position(),
                count: this.#positions(),
              }
            )
          : t(
              'Moving {name}, position {position} of {count}, level {level}. Use the up and down arrow keys to move it, left and right to change its level, Enter to drop it, or Escape to cancel.',
              {
                name: this.#options.label,
                position: this.#position(),
                count: this.#positions(),
                level: this.#level,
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

    const {label} = this.#options;
    if (!this.#isMoved()) {
      this.#options.announce(t('Canceled moving {name}', {name: label}));
      return;
    }

    const place = this.#place();
    this.#options.announce(
      place
        ? t('Moved {name} to position {position} in {list}', {
            name: label,
            position: place.position,
            list: place.list,
          })
        : this.#level === undefined
          ? t('Moved {name} to position {position}', {
              name: label,
              position: this.#position(),
            })
          : t('Moved {name} to position {position}, level {level}', {
              name: label,
              position: this.#position(),
              level: this.#level,
            })
    );
    this.#options.onCommit(this.#gap, this.#level);
  }

  /** Whether the chosen gap and level differ from where the item is. */
  #isMoved(): boolean {
    return (
      this.#gap !== this.#options.from ||
      this.#level !== this.#options.levels?.from
    );
  }

  /** The levels the item can take in `gap`; any, outside a tree. */
  #levelsAt(gap: number): number[] | null {
    return this.#options.levels?.at(gap) ?? null;
  }

  /** The chosen place within one of several lists, if they're named. */
  #place(): {position: number; count: number; list: string} | null {
    return this.#options.positionAt?.(this.#gap) ?? null;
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
    const gap = this.#landable(this.#next(this.#gap, direction), direction);
    if (gap !== null) {
      this.#goTo(gap);
    }
  }

  /** Jumps to the first gap the item can land in, from `gap` on. */
  #jump(gap: number, direction: -1 | 1): void {
    const {from, span} = this.#options;
    const landable = this.#landable(
      gap >= from && gap <= from + span ? from : gap,
      direction
    );
    if (landable !== null) {
      this.#goTo(landable);
    }
  }

  /** The first gap the item can land in, from `gap` toward `direction`. */
  #landable(gap: number, direction: -1 | 1): number | null {
    while (gap >= 0 && gap <= this.#options.count) {
      if (
        this.#levelsAt(gap)?.length !== 0 &&
        (gap === this.#options.from || this.#options.canLand?.(gap) !== false)
      ) {
        return gap;
      }

      gap = this.#next(gap, direction);
    }

    return null;
  }

  /** The gap after `gap` in `direction`, counting the item's own as one. */
  #next(gap: number, direction: -1 | 1): number {
    const {from, span} = this.#options;

    if (gap === from) {
      return direction === 1 ? from + span + 1 : from - 1;
    }

    gap += direction;
    // Back into the item's own gaps, which all leave it where it is.
    return gap >= from && gap <= from + span ? from : gap;
  }

  #goTo(gap: number): void {
    const levels = this.#levelsAt(gap);
    const level =
      levels && this.#level !== undefined
        ? closest(
            levels,
            gap === this.#options.from
              ? this.#options.levels!.from
              : this.#level
          )
        : undefined;

    if (gap === this.#gap && level === this.#level) {
      return;
    }

    this.#gap = gap;
    this.#level = level;
    this.#preview();
  }

  /** Moves the item a level in, toward its parent's children, or out. */
  #changeLevel(direction: -1 | 1): void {
    const levels = this.#levelsAt(this.#gap);
    if (!levels || this.#level === undefined) {
      return;
    }

    const level = levels[levels.indexOf(this.#level) + direction];
    if (level === undefined) {
      return;
    }

    this.#level = level;
    this.#preview();
  }

  #preview(): void {
    this.#options.onPreview(this.#isMoved() ? this.#gap : null, this.#level);
    const place = this.#place();
    this.#options.announce(
      place
        ? t('Position {position} of {count} in {list}', place)
        : this.#level === undefined
          ? t('Position {position} of {count}', {
              position: this.#position(),
              count: this.#positions(),
            })
          : t('Position {position} of {count}, level {level}', {
              position: this.#position(),
              count: this.#positions(),
              level: this.#level,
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
      case 'ArrowRight': {
        const forward = (event.key === 'ArrowRight') !== rtl;
        if (this.#options.levels) {
          this.#changeLevel(forward ? 1 : -1);
        } else {
          this.#step(forward ? 1 : -1);
        }
        break;
      }
      case 'Home':
        this.#jump(0, 1);
        break;
      case 'End':
        this.#jump(this.#options.count, -1);
        break;
      case 'Enter':
      case ' ':
        this.#pressed.add(event.key);
        break;
      case 'Escape':
        this.cancel();
        this.#claimEscapeRelease();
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

  /**
   * Claims the release of the Escape that canceled the move, as popovers and
   * other overlays around the list close on Escape's keyup.
   */
  #claimEscapeRelease(): void {
    const button = this.#options.button;
    const onKeyUp = (event: KeyboardEvent): void => {
      if (event.key === 'Escape') {
        claimEscape(event);
        button.removeEventListener('keyup', onKeyUp, true);
      }
    };
    button.addEventListener('keyup', onKeyUp, true);
  }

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

/** The value in `values` nearest `target`, the lower one on a tie. */
function closest(values: number[], target: number): number | undefined {
  return values.reduce<number | undefined>(
    (best, value) =>
      best === undefined || Math.abs(value - target) < Math.abs(best - target)
        ? value
        : best,
    undefined
  );
}
