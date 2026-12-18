import {html, LitElement, nothing, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';
import {ifDefined} from 'lit/directives/if-defined.js';
import styles from './reorder-button.styles.js';
import {t} from '@src/utilities/translate';
import '../action-menu/action-menu.js';
import '../action-item/action-item.js';
import '../button/button.js';
import '../icon/icon.js';

export type ReorderPosition = 'first' | 'middle' | 'last' | 'only';
export type ReorderDirection = 'up' | 'down';
/** The directions a `nested` reorder button can emit. */
export type NestedReorderDirection = ReorderDirection | 'indent' | 'outdent';
export type ReorderOrientation = 'vertical' | 'horizontal';

/** Somewhere else the item can be moved to, beyond its own list. */
export interface ReorderMove {
  /** Reported back in `craft-move`'s `detail.value`. */
  value: string;
  label: string;
  icon?: string | null;
}

/**
 * @summary A drag handle that also exposes "Move up"/"Move down" actions via a
 * menu, for reordering an item within a list. Horizontal lists get "Move
 * forward"/"Move backward" instead (see `orientation`).
 * @since 1.0
 *
 * @dependency craft-action-menu
 * @dependency craft-action-item
 * @dependency craft-button
 * @dependency craft-icon
 *
 * @fires {CustomEvent<{direction: ReorderDirection}>} craft-reorder - Emitted when the
 *   user chooses a move action. `event.detail.direction` is `'up'` or `'down'`
 *   regardless of orientation: `'up'` always means toward the start of the list
 *   ("Move forward" when horizontal) and `'down'` toward the end. A `nested`
 *   button can also emit `'indent'` and `'outdent'`.
 * @fires {CustomEvent<{value: string}>} craft-move - Emitted when the user
 *   chooses one of the `moves`. `event.detail.value` is that move's `value`.
 * @fires {CustomEvent<void>} craft-reorder-start - Emitted when the user
 *   chooses Move (see `moveMode`). The list starts a `ReorderSession` for the
 *   item.
 */
export default class CraftReorderButton extends LitElement {
  static override styles = [styles];

  /** Accessible label for the drag handle. Defaults to a localized "Reorder". */
  @property() label: string | null = null;

  /**
   * The item's position within its list. Disables "Move up" at `first` and
   * "Move down" at `last`.
   */
  @property({reflect: true}) position: ReorderPosition = 'middle';

  /**
   * The list's flow direction. `vertical` (default) renders Move up/down;
   * `horizontal` renders Move forward/backward, with left/right arrows that
   * honor the closest writing direction (`dir` attribute, falling back to the
   * document direction) so "forward" always points toward the start of the
   * list. `position` semantics are unchanged: `first` disables the
   * up/forward action, `last` the down/backward one.
   */
  @property({reflect: true}) orientation: ReorderOrientation = 'vertical';

  /**
   * Somewhere else the item can go, listed after the reorder actions — "Move
   * to {page}", say, for an item that can change lists. A JS property only.
   */
  @property({attribute: false}) moves: ReorderMove[] = [];

  /** Theme variant forwarded to the underlying invoker button. */
  @property({reflect: true}) variant: string = 'plain';

  /**
   * Forwarded to the underlying invoker button, to pull it out by the space
   * around its icon so the icon lines up with the content beside it. See
   * `craft-button`'s `flush`.
   */
  @property({reflect: true}) flush?: string;

  /**
   * Disables the button: blocks pointer interaction (so it can't open the menu or
   * act as a drag handle), prevents reorder actions, and visually dims it. Defaults
   * to `false`.
   */
  @property({reflect: true, type: Boolean}) disabled = false;

  /**
   * Adds "Indent" and "Outdent" actions, for items in a tree. Off by default,
   * so flat lists only ever receive `'up'`/`'down'`.
   */
  @property({reflect: true, type: Boolean}) nested = false;

  /** Whether the item can become a child of the item before it. */
  @property({attribute: 'can-indent', type: Boolean}) canIndent = false;

  /** Whether the item can move out to its parent's level. */
  @property({attribute: 'can-outdent', type: Boolean}) canOutdent = false;

  /**
   * Adds a Move action, which emits `craft-reorder-start` so the list can let
   * the item be moved with the arrow keys (see `ReorderSession`). Set by the
   * list that handles it.
   */
  @property({attribute: 'move-mode', type: Boolean}) moveMode = false;

  /** Set while the item is being moved from the keyboard. */
  @property({reflect: true, type: Boolean}) moving = false;

  /** Whether focus is inside the button. */
  private _hasFocus = false;

  /**
   * Whether the button was taken out of the page with focus inside it, during
   * the current task. A list moving the button takes it out and puts it back
   * in the same task.
   */
  private _movedWhileFocused = false;

  constructor() {
    super();
    this.addEventListener('focusin', () => {
      this._hasFocus = true;
    });
    this.addEventListener('focusout', (event) => {
      // Moving a focused element drops focus with no `relatedTarget` (Firefox
      // fires no focusout at all), and so does clicking somewhere unfocusable.
      // A move puts focus back in the same task, so check once it's over.
      const to = event.relatedTarget;
      if (to instanceof Node && !this.contains(to)) {
        this._hasFocus = false;
      } else if (!to) {
        setTimeout(() => {
          if (this.isConnected && !this.matches(':focus-within')) {
            this._hasFocus = false;
          }
        });
      }
    });
  }

  override connectedCallback() {
    super.connectedCallback();

    if (!this._movedWhileFocused) {
      return;
    }

    this._movedWhileFocused = false;
    const active = document.activeElement;
    if (!active || active === document.body) {
      this.focus();
    }
  }

  override disconnectedCallback() {
    super.disconnectedCallback();

    if (!this._hasFocus) {
      return;
    }

    this._movedWhileFocused = true;
    setTimeout(() => {
      this._movedWhileFocused = false;
      if (!this.isConnected) {
        this._hasFocus = false;
      }
    });
  }

  override updated(changed: PropertyValues<this>) {
    super.updated(changed);
    if (changed.has('disabled')) {
      if (this.disabled) {
        this.setAttribute('aria-disabled', 'true');
      } else {
        this.removeAttribute('aria-disabled');
      }
    }
  }

  /** Focuses the button that opens the menu. */
  override focus(options?: FocusOptions): void {
    this.shadowRoot?.querySelector<HTMLElement>('craft-button')?.focus(options);
  }

  /**
   * Whether Move has anywhere to take the item. In a tree, an only child can
   * still change level or leave its parent.
   */
  private _canStartMove(): boolean {
    return this.position !== 'only' || this.nested;
  }

  private _canMove(direction: NestedReorderDirection): boolean {
    switch (direction) {
      case 'up':
        return this.position !== 'first' && this.position !== 'only';
      case 'down':
        return this.position !== 'last' && this.position !== 'only';
      case 'indent':
        return this.nested && this.canIndent;
      case 'outdent':
        return this.nested && this.canOutdent;
    }
  }

  private _reorder(direction: NestedReorderDirection) {
    if (this.disabled || !this._canMove(direction)) {
      return;
    }

    // Before the list hears about the move: it can disable or hide the item
    // that was chosen, which would take focus with it.
    if (this.matches(':focus-within')) {
      this.focus();
    }

    this.dispatchEvent(
      new CustomEvent<{direction: NestedReorderDirection}>('craft-reorder', {
        detail: {direction},
        bubbles: true,
        composed: true,
      })
    );
  }

  private _startMove() {
    if (this.disabled || !this._canStartMove()) {
      return;
    }

    // Keys go to the invoker while the item moves, so it needs focus before
    // the list starts listening for them.
    this.focus();

    this.dispatchEvent(
      new CustomEvent('craft-reorder-start', {bubbles: true, composed: true})
    );
  }

  private _move(value: string) {
    if (this.disabled) {
      return;
    }

    this.dispatchEvent(
      new CustomEvent<{value: string}>('craft-move', {
        detail: {value},
        bubbles: true,
        composed: true,
      })
    );
  }

  /** Whether the closest writing direction is RTL (same lookup as `craft-field`). */
  private _isRtl(): boolean {
    const dir =
      (this.closest('[dir]') as HTMLElement | null)?.getAttribute('dir') ??
      document.documentElement.getAttribute('dir');
    return dir?.toLowerCase() === 'rtl';
  }

  /**
   * The menu is part of the button, so its own events stay inside it: leaving
   * the shadow root, they'd read as the button's. `craft-reorder` and
   * `craft-move` are what it reports instead.
   */
  private _stopMenuEvent = (event: Event) => {
    if (event.target === event.currentTarget) {
      event.stopPropagation();
    }
  };

  override render() {
    const label = this.label ?? t('Reorder');
    const horizontal = this.orientation === 'horizontal';
    const rtl = horizontal && this._isRtl();
    // "up" = toward the start of the list; on horizontal lists that's the
    // inline-start side, so the arrows flip with the writing direction.
    const upIcon = horizontal
      ? rtl
        ? 'arrow-right'
        : 'arrow-left'
      : 'arrow-up';
    const downIcon = horizontal
      ? rtl
        ? 'arrow-left'
        : 'arrow-right'
      : 'arrow-down';
    const upLabel = horizontal ? t('Move forward') : t('Move up');
    const downLabel = horizontal ? t('Move backward') : t('Move down');

    return html`
      <craft-action-menu
        ?disabled="${this.disabled}"
        @craft-show=${this._stopMenuEvent}
        @craft-hide=${this._stopMenuEvent}
        @craft-after-show=${this._stopMenuEvent}
        @craft-after-hide=${this._stopMenuEvent}
        @craft-select=${this._stopMenuEvent}
      >
        <craft-button
          slot="invoker"
          type="button"
          icon
          inherit
          size="small"
          variant="${this.variant}"
          flush=${ifDefined(this.flush)}
          ?disabled="${this.disabled}"
          .active=${this.moving}
        >
          <craft-icon label="${label}">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 512">
              <path
                fill="currentColor"
                d="M71.3 295.6c-21.9-21.9-21.9-57.3 0-79.2s57.3-21.9 79.2 0 21.9 57.3 0 79.2-57.4 21.9-79.2 0Zm113.1-113.1c-21.9-21.9-21.9-57.3 0-79.2s57.3-21.9 79.2 0c21.9 21.9 21.9 57.3 0 79.2s-57.3 21.8-79.2 0Zm0 147c21.9-21.9 57.3-21.9 79.2 0 21.9 21.9 21.9 57.3 0 79.2s-57.3 21.9-79.2 0c-21.9-21.8-21.9-57.3 0-79.2Zm113.1-113.1c21.9-21.9 57.3-21.9 79.2 0s21.9 57.3 0 79.2-57.3 21.9-79.2 0c-21.8-21.9-21.8-57.3 0-79.2Z"
              />
            </svg>
          </craft-icon>
        </craft-button>

        <div slot="content">
          ${
            this.moveMode
              ? html`<craft-action-item
                  icon="up-down-left-right"
                  ?disabled="${!this._canStartMove()}"
                  @click="${() => this._startMove()}"
                  data-action="move"
                  >${t('Move')}</craft-action-item
                >`
              : nothing
          }
          <craft-action-item
            icon="${upIcon}"
            ?disabled="${!this._canMove('up')}"
            @click="${() => this._reorder('up')}"
            data-action="moveUp"
            command="--move-up"
            >${upLabel}</craft-action-item
          >
          <craft-action-item
            icon="${downIcon}"
            ?disabled="${!this._canMove('down')}"
            @click="${() => this._reorder('down')}"
            data-action="moveDown"
            command="--move-down"
            >${downLabel}</craft-action-item
          >
          ${
            this.nested
              ? html`
                  <craft-action-item
                    icon="${this._isRtl() ? 'arrow-left' : 'arrow-right'}"
                    ?disabled="${!this._canMove('indent')}"
                    @click="${() => this._reorder('indent')}"
                    data-action="indent"
                    >${t('Indent')}</craft-action-item
                  >
                  <craft-action-item
                    icon="${this._isRtl() ? 'arrow-right' : 'arrow-left'}"
                    ?disabled="${!this._canMove('outdent')}"
                    @click="${() => this._reorder('outdent')}"
                    data-action="outdent"
                    >${t('Outdent')}</craft-action-item
                  >
                `
              : nothing
          }
          ${
            this.moves.length > 0
              ? html`
                  <hr class="separator" />
                  ${this.moves.map(
                    (move) => html`
                      <craft-action-item
                        icon="${ifDefined(move.icon ?? undefined)}"
                        @click="${() => this._move(move.value)}"
                        >${move.label}</craft-action-item
                      >
                    `
                  )}
                `
              : nothing
          }
        </div>
      </craft-action-menu>
    `;
  }
}

if (!customElements.get('craft-reorder-button')) {
  customElements.define('craft-reorder-button', CraftReorderButton);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-reorder-button': CraftReorderButton;
  }
}
