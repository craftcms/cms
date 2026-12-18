import type {PropertyValues, TemplateResult} from 'lit';
import {html, LitElement, nothing} from 'lit';
import {property, state} from 'lit/decorators.js';
import {styleMap} from 'lit/directives/style-map.js';
import hostStyles from '@src/styles/host.styles.js';
import {t} from '@src/utilities/translate.js';
import {trapFocus} from '@src/utilities/focus-trap.js';
import {
  focusReturnFor,
  isFocusable,
  type FocusReturnResolver,
} from '@src/utilities/focus-return.js';
import {swallowHeldEnterKeyup} from '@src/utilities/enter-keyup.js';
import styles from './dialog.styles.js';
import '../button/button.js';
import '../icon/icon.js';
import '../resize-grips/resize-grips.js';
import type {ResizeGripsSize} from '../resize-grips/resize-grips.js';

let nextId = 0;

/**
 * How many open non-modal dialogs are holding the page's scroll.
 *
 * Counted rather than toggled, because dialogs stack — a selector modal opened
 * from a slideout — and only the last one to close should hand scrolling back.
 * `no-scroll` is the CP's existing convention (the legacy stylesheet and
 * `panel-stack.css` both define it), so this cooperates with the slideouts
 * rather than fighting them over `body.style.overflow`.
 */
let scrollLocks = 0;

function lockPageScroll(): void {
  if (scrollLocks++ === 0) {
    document.body.classList.add('no-scroll');
  }
}

function releasePageScroll(): void {
  if (scrollLocks > 0 && --scrollLocks === 0) {
    document.body.classList.remove('no-scroll');
  }
}

/**
 * @summary A modal dialog over a native `<dialog>`.
 *
 * Being modal, it takes focus and blocks the page behind it — so reach for it
 * when a person genuinely has to deal with something before continuing, and
 * for anything less use a `craft-popover` or an inline `craft-callout`.
 *
 * Set `open` to show it; default-slot
 * children render as the body, `slot="footer"` children render in a footer, and
 * any descendant with `data-dialog="close"` closes the dialog when clicked.
 *
 * The chrome lives in the shadow root and content is projected through real
 * `<slot>` elements, so slotted nodes are never moved. That matters for
 * framework-rendered content: Vue crashes if it re-patches a subtree a web
 * component has relocated, and any child arriving after `connectedCallback`
 * would miss a one-shot relocation pass anyway.
 *
 * Subclasses override {@link renderHeader}, {@link renderBody} and
 * {@link renderFooter} rather than `render()`, and resize themselves through the
 * `--c-dialog-*` custom properties.
 *
 * The header renders when there is something to put in it — a `label`, a close
 * button, or both. Set `no-close` on a dialog that dismisses itself some other
 * way; with no label either, the header is dropped rather than left as an empty
 * band of padding. Set `no-header` to drop it outright when the content draws
 * its own title; the `label` still names the dialog.
 *
 * @slot - The dialog body.
 * @slot footer - Footer content, typically buttons.
 * @csspart dialog - The native `<dialog>` element.
 * @csspart surface - The visible panel inside it.
 *
 * @cssproperty --c-dialog-block-size - The surface's height. Defaults to
 *   `auto`, and to `100dvh` under `fullscreen`.
 * @cssproperty --c-modal-header-height - The header's minimum height, shared
 *   with modal panes.
 * @cssproperty --c-modal-footer-height - The footer's minimum height, shared
 *   with modal panes.
 * @csspart header - The header row.
 * @csspart title - The heading.
 * @csspart close - The header close button.
 * @csspart body - The scrolling body region.
 * @csspart footer - The footer row.
 *
 * @fires craft-show - The dialog has opened.
 * @fires craft-before-hide - A dismissal was asked for, by the close button,
 *   Escape or the backdrop. Cancelable: call `preventDefault()` to keep the
 *   dialog open — for confirming away unsaved work, say. Does not fire when
 *   `open` is set to false directly, which is a decision already made.
 * @fires craft-hide - The dialog has closed.
 * @fires craft-after-show - The dialog has opened and finished updating.
 * @fires craft-after-hide - The dialog has closed and finished updating.
 *
 * @example
 * const dialog = document.createElement('craft-dialog');
 * dialog.setAttribute('open', '');
 * dialog.append(message);
 * document.body.appendChild(dialog);
 */
export default class CraftDialog extends LitElement {
  static override styles = [hostStyles, styles];

  /** Whether the dialog is showing. */
  @property({type: Boolean, reflect: true}) open = false;

  /** Title shown in the dialog header. */
  @property() label = '';

  /**
   * Open with `show()` instead of `showModal()`, keeping the dialog out of the
   * top layer.
   *
   * The top layer paints above everything, including menus that append
   * themselves to `<body>` — which is most of the legacy jQuery CP. A dialog
   * hosting that kind of content has to stay in the normal stacking context.
   * The platform stops managing the backdrop, Escape and focus containment in
   * this mode, so the component supplies all three.
   */
  @property({type: Boolean, attribute: 'non-modal', reflect: true})
  nonModal = false;

  /** Fill the viewport. */
  @property({type: Boolean, reflect: true}) fullscreen = false;

  /** Close when the backdrop is clicked. Off by default. */
  @property({type: Boolean, attribute: 'close-on-outside-click'})
  closeOnOutsideClick = false;

  /**
   * Drop the header's close button.
   *
   * Negated because the button is on by default, and a boolean attribute can
   * only express presence. Set it on a dialog that provides its own dismissal —
   * a Cancel button in the footer, say — so the header isn't kept alive by a
   * control that isn't there.
   */
  @property({type: Boolean, attribute: 'no-close', reflect: true})
  noClose = false;

  /**
   * Drop the header row, close button included.
   *
   * For content that draws its own title. The `label` still names the dialog
   * through a hidden heading, so keep it matching that title, and give the
   * dialog a visible way out — a Cancel button in the footer, say — since the
   * close button goes too.
   */
  @property({type: Boolean, attribute: 'no-header', reflect: true})
  noHeader = false;

  /**
   * Decides where focus goes once the dialog closes.
   *
   * Called with whatever had focus when the dialog opened, when the dialog was
   * modal, held focus as it closed, or left focus on the page body. If it
   * returns an element that can take focus, that element gets it.
   *
   * Without it, or when it returns nothing that can take focus, focus goes
   * back to the opener. When the opener can't take it by then, such as an item
   * in a menu that has since closed, focus goes to that menu's button instead,
   * as `focusReturnFor()` from `utilities/focus-return` finds it. Set this for
   * any other target, and look it up when it's called rather than holding on
   * to an element.
   */
  @property({attribute: false})
  returnFocus?: (opener: HTMLElement | null) => HTMLElement | null | undefined;

  #opener: HTMLElement | null = null;

  /** {@link focusReturnFor} the opener, captured while its menus are intact. */
  #defaultReturn: FocusReturnResolver | null = null;

  /**
   * Adds grips along the surface's inline-end and block-end edges, and in
   * their corner, for resizing it. It stays centered as it's resized. Not
   * offered while `fullscreen`.
   */
  @property({type: Boolean, reflect: true}) resizable = false;

  /**
   * Remembers a `resizable` dialog's size in local storage under this key, so
   * the next dialog with the same key opens at it. Give each kind of dialog
   * its own key.
   */
  @property({attribute: 'storage-key'}) storageKey = '';

  /** The size the grips last reported, or `null`s for the surface's own. */
  @state() private resizedSize: ResizeGripsSize = {width: null, height: null};

  protected readonly titleId = `craft-dialog-title-${++nextId}`;

  /**
   * Mirrors `open` so lifecycle events fire on a real transition rather than
   * on the first render, where Lit reports every property as changed.
   */
  #lastOpened = false;

  #releaseFocusTrap: (() => void) | null = null;

  #holdsScrollLock = false;

  /**
   * Watches light-DOM children so an empty footer collapses.
   *
   * Deliberately not `slotchange`: happy-dom assigns slotted nodes but never
   * dispatches that event, so anything keyed off it is dead under the unit
   * tests. A childList observer behaves the same in both.
   */
  #childObserver: MutationObserver | null = null;

  override connectedCallback(): void {
    super.connectedCallback();

    this.addEventListener('click', this.#onHostClick);
    this.addEventListener('keydown', this.#onHostKeydown);

    this.#childObserver = new MutationObserver(() => this.requestUpdate());
    this.#childObserver.observe(this, {childList: true});
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();

    this.removeEventListener('click', this.#onHostClick);
    this.removeEventListener('keydown', this.#onHostKeydown);

    this.#childObserver?.disconnect();
    this.#childObserver = null;

    this.#releaseFocusTrap?.();
    this.#releaseFocusTrap = null;

    this.#opener = null;
    this.#defaultReturn = null;

    // Removed while still open — an unmounting Vue view, say — must not leave
    // the page stuck.
    this.#releaseScrollLock();
    swallowHeldEnterKeyup();
  }

  /** The native element, once rendered. */
  protected get dialogElement(): HTMLDialogElement | null {
    return this.shadowRoot?.querySelector('dialog') ?? null;
  }

  protected get hasFooter(): boolean {
    return this.querySelector(':scope > [slot="footer"]') !== null;
  }

  override render(): TemplateResult {
    return html`
      ${
        this.nonModal && this.open
          ? html`<div
              class="backdrop"
              part="backdrop"
              @click=${this.#onBackdropClick}
            ></div>`
          : nothing
      }
      <dialog
        part="dialog"
        aria-labelledby=${this.label !== '' ? this.titleId : nothing}
        @cancel=${this.#onNativeCancel}
        @close=${this.#onNativeClose}
        @click=${this.#onDialogClick}
      >
        ${
          this.resizable && !this.fullscreen
            ? html`<div class="frame">
                ${this.#renderSurface()}
                <craft-resize-grips
                  storage-key=${this.storageKey}
                  @craft-resize=${this.#onResize}
                ></craft-resize-grips>
              </div>`
            : this.#renderSurface()
        }
      </dialog>
    `;
  }

  #renderSurface(): TemplateResult {
    const {width, height} = this.resizedSize;
    const resizing = this.resizable && !this.fullscreen;

    return html`<div
      class="surface"
      part="surface"
      style=${styleMap({
        'inline-size': resizing && width !== null ? `${width}px` : undefined,
        'block-size': resizing && height !== null ? `${height}px` : undefined,
      })}
    >
      ${this.hasHeader ? this.renderHeader() : this.renderHiddenTitle()}
      ${this.renderBody()} ${this.renderFooter()}
    </div>`;
  }

  #onResize = (event: CustomEvent<ResizeGripsSize>): void => {
    event.stopPropagation();
    this.resizedSize = event.detail;
  };

  /**
   * Whether to render the header at all.
   *
   * It goes under `no-header`, and when there is nothing to put in it — no
   * label *and* no close button — because the row is otherwise just a band of
   * padding above the body. A close button on its own is reason enough to keep
   * it; it needs somewhere to live.
   */
  protected get hasHeader(): boolean {
    return !this.noHeader && (this.label !== '' || !this.noClose);
  }

  /**
   * The heading `aria-labelledby` points at when there is no header row.
   *
   * `hidden` rather than visually hidden: the content draws its own title, so
   * a second heading would only repeat it in a screen reader's heading list.
   * A hidden element still supplies the name it is referenced for.
   */
  protected renderHiddenTitle(): TemplateResult | typeof nothing {
    return this.label === ''
      ? nothing
      : html`<h2 part="title" id=${this.titleId} hidden>${this.label}</h2>`;
  }

  protected renderHeader(): TemplateResult {
    return html`
      <header class="header" part="header">
        ${
          this.label === ''
            ? html`<div></div>`
            : html`<h2 class="title" part="title" id=${this.titleId}>
                ${this.label}
              </h2>`
        }
        ${
          this.noClose
            ? nothing
            : html`<craft-button
                type="button"
                icon="xmark-large"
                size="small"
                variant="plain"
                flush="inline-end block"
                class="close"
                part="close"
                tabindex="0"
                aria-label=${t('Close')}
                @click=${() => this.requestClose()}
              ></craft-button>`
        }
      </header>
    `;
  }

  protected renderBody(): TemplateResult {
    return html`<div class="body" part="body"><slot></slot></div>`;
  }

  protected renderFooter(): TemplateResult {
    return html`
      <footer class="footer" part="footer" ?hidden=${!this.hasFooter}>
        <slot name="footer"> </slot>
      </footer>
    `;
  }

  protected override updated(changed: PropertyValues): void {
    super.updated(changed);

    // The grips measure the surface, not the frame around it, for its max size.
    const grips = this.shadowRoot?.querySelector('craft-resize-grips');
    const surface = this.shadowRoot?.querySelector<HTMLElement>('.surface');
    if (grips && surface && grips.target !== surface) {
      grips.target = surface;
    }

    if (this.open === this.#lastOpened) {
      return;
    }

    this.#lastOpened = this.open;
    this.open ? this.#showDialog() : this.#hideDialog();
    this.#emitLifecycle(this.open);
  }

  /**
   * Focuses the dialog's title, so a screen reader starts from it, rather
   * than the first focusable element the dialog would otherwise focus. Call
   * it once the dialog has opened (`craft-after-show`). Does nothing when the
   * dialog has no visible title.
   */
  focusTitle(): void {
    const title = this.renderRoot.querySelector<HTMLElement>(
      `#${this.titleId}`
    );
    if (!title || title.hidden) {
      return;
    }
    title.tabIndex = -1;
    title.focus();
  }

  #showDialog(): void {
    const dialog = this.dialogElement;
    const focused = document.activeElement;
    this.#opener = focused instanceof HTMLElement ? focused : null;
    this.#defaultReturn = focusReturnFor(this.#opener);

    if (dialog && !dialog.open) {
      // `showModal()` throws if the dialog is already open, hence the guard.
      this.nonModal ? dialog.show() : dialog.showModal();
    }

    // `showModal()` contains focus and scroll for us; `show()` does neither.
    if (this.nonModal) {
      this.#releaseFocusTrap?.();
      this.#releaseFocusTrap = trapFocus(this);

      if (!this.#holdsScrollLock) {
        this.#holdsScrollLock = true;
        lockPageScroll();
      }
    }
  }

  #hideDialog(): void {
    const dialog = this.dialogElement;
    const opener = this.#opener;
    const defaultReturn = this.#defaultReturn;
    this.#opener = null;
    this.#defaultReturn = null;
    // Only known while the native dialog is still open. When the platform
    // closed it by itself, its own return has already run.
    let focusWasInside = false;

    if (dialog?.open) {
      focusWasInside = this.matches(':focus-within');
      dialog.close();
    }

    this.#releaseFocusTrap?.();
    this.#releaseFocusTrap = null;

    this.#releaseScrollLock();
    swallowHeldEnterKeyup();

    const active = document.activeElement;
    const focusIsLost = !isFocusable(active) || this.contains(active);

    if (!this.nonModal || focusWasInside || focusIsLost) {
      this.#returnFocusToTarget(opener, defaultReturn, focusIsLost);
    }
  }

  /**
   * Runs after the browser's own return, which `close()` does synchronously.
   * That return fails when the opener can't take focus, leaving focus on the
   * page body, and the default target steps in.
   */
  #returnFocusToTarget(
    opener: HTMLElement | null,
    defaultReturn: FocusReturnResolver | null,
    focusIsLost: boolean
  ): void {
    const target = this.returnFocus?.(opener);

    if (isFocusable(target)) {
      target.focus();
      return;
    }

    if (focusIsLost) {
      defaultReturn?.()?.focus();
    }
  }

  /** Idempotent, so teardown can't release a lock this dialog never took. */
  #releaseScrollLock(): void {
    if (this.#holdsScrollLock) {
      this.#holdsScrollLock = false;
      releasePageScroll();
    }
  }

  /**
   * `craft-show`/`craft-hide` fire on the transition; the `after` pair fires
   * once this update has settled. All four bubble and are composed, so
   * listeners outside the host's shadow root receive them.
   */
  #emitLifecycle(opened: boolean): void {
    this.#dispatch(opened ? 'craft-show' : 'craft-hide');

    void this.updateComplete.then(() => {
      if (this.open !== opened) {
        return;
      }

      this.#dispatch(opened ? 'craft-after-show' : 'craft-after-hide');
    });
  }

  #dispatch(name: string): void {
    this.dispatchEvent(new CustomEvent(name, {bubbles: true, composed: true}));
  }

  /**
   * A request to dismiss — Escape, the close button, a `data-dialog="close"`
   * click, or the backdrop.
   *
   * Every dismissal path funnels through here so a subclass can route the
   * intent somewhere else (a controller that may refuse it, say) instead of
   * intercepting four listeners and the platform's own Escape handling.
   */
  protected requestClose(): void {
    // Every dismissal — the close button, Escape, the backdrop — comes through
    // here, so asking once covers all of them. Cancelable, for a dialog holding
    // work that would be lost.
    const allowed = this.dispatchEvent(
      new CustomEvent('craft-before-hide', {
        bubbles: true,
        composed: true,
        cancelable: true,
      })
    );

    if (allowed) {
      this.open = false;
    }
  }

  /**
   * The platform's Escape handling for a modal dialog. Prevented so the close
   * goes through {@link requestClose} like every other dismissal; the base
   * implementation then closes it anyway.
   */
  #onNativeCancel = (event: Event): void => {
    event.preventDefault();
    this.requestClose();
  };

  /**
   * The platform closes a modal dialog on Escape by itself and fires `close`;
   * syncing here covers that as well as any direct `dialogElement.close()`.
   */
  #onNativeClose = (): void => {
    this.open = false;
  };

  /**
   * Escape dismisses the dialog unless something inside it claimed the key
   * first — an open menu or popover, or a search field clearing itself.
   *
   * Handled here in modal mode too, rather than left to the platform: modal
   * dialogs opened without user activation share a close watcher group, and
   * once one closes itself asynchronously (as the element selector does), the
   * browser can stop sending Escape to the dialog beneath it. Preventing the
   * key keeps the platform from also acting on it; `#onNativeCancel` still
   * covers Escape pressed with focus outside the dialog.
   */
  #onHostKeydown = (event: KeyboardEvent): void => {
    if (
      !this.open ||
      event.key !== 'Escape' ||
      event.defaultPrevented ||
      event.isComposing
    ) {
      return;
    }

    event.preventDefault();
    this.requestClose();
  };

  /**
   * Honors the `data-dialog="close"` convention on slotted content. Shadow-tree
   * clicks retarget to the host and can't be matched with `closest()`, so the
   * header's own close button is wired directly instead.
   */
  #onHostClick = (event: MouseEvent): void => {
    const target = event.target as HTMLElement | null;

    if (target?.closest?.('[data-dialog="close"]')) {
      this.requestClose();
    }
  };

  /** A click on the backdrop of a modal dialog targets the dialog itself. */
  #onDialogClick = (event: MouseEvent): void => {
    if (this.closeOnOutsideClick && event.target === this.dialogElement) {
      this.requestClose();
    }
  };

  #onBackdropClick = (): void => {
    if (this.closeOnOutsideClick) {
      this.requestClose();
    }
  };
}

if (!customElements.get('craft-dialog')) {
  customElements.define('craft-dialog', CraftDialog);
}
