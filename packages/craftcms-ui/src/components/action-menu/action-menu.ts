import {
  css,
  html,
  type PropertyValues,
  type ReactiveElement,
  render,
} from 'lit';
import {property, queryAssignedElements} from 'lit/decorators.js';
import type CraftActionItem from '@src/components/action-item/action-item';
import {t} from '@src/utilities/translate';
import {uniqueId} from '@src/utilities/unique-id.js';
import {Variant} from '@src/constants/variants';
import {
  submenuHoverIntent,
  type HoverIntentMember,
} from '@src/utilities/hover-intent.js';
import {
  placementForDirection,
  VIEWPORT_MARGIN,
} from '@src/utilities/overlay-layer.js';
import CraftPopover from '../popover/popover.js';
import type {
  ActionMenuActions,
  ActionMenuItem,
  ActionMenuItemButton,
  ActionMenuItemGroup,
  ActionMenuItemLink,
  ActionMenuItemSubmenu,
} from './action-menu.types.js';

import '../action-item/action-item.js';
import '../input-search/input-search.js';
import type CraftInputSearch from '../input-search/input-search.js';

export type ActionMenuSelectDetail =
  | {item: ActionMenuItemButton | ActionMenuItemLink}
  | {item: CraftActionItem};

export type {
  ActionMenuActions,
  ActionMenuItem,
  ActionMenuItemHr,
  ActionMenuItemDisplay,
  ActionMenuItemButton,
  ActionMenuItemLink,
  ActionMenuItemSubmenu,
  ActionMenuItemsProvider,
  ActionShortcut,
} from './action-menu.types.js';

/** Whether `item` is the invoker a submenu is opened from. */
function isSubmenuInvoker(item: Element): boolean {
  return (
    item.slot === 'invoker' &&
    item.parentElement instanceof CraftActionMenu &&
    item.parentElement.submenu
  );
}

/**
 * How far a submenu reaches over the menu it opens from, in pixels, so it
 * reads as stacked on it.
 */
const SUBMENU_OVERLAP = 8;

/** The action menu around `el`, not counting a menu `el` is the invoker of. */
function menuAround(el: Element): CraftActionMenu | null {
  return el.parentElement?.closest('craft-action-menu') ?? null;
}

/**
 * The menu whose item `el` is, for keyboard navigation, searching, and
 * closing on a click: the menu it sits in, except that a submenu's invoker
 * is an item of the menu around the submenu, and so is everything in a
 * submenu that a search has flattened into that menu.
 */
function ownerMenu(el: Element): CraftActionMenu | null {
  let menu = el.closest('craft-action-menu');

  if (menu && isSubmenuInvoker(el) && el.parentElement === menu) {
    menu = menuAround(menu);
  }

  while (menu?.flattened) {
    menu = menuAround(menu);
  }

  return menu;
}

/**
 * Styles a separator between groups of items. It's in the light DOM, inside
 * the slotted content, where the menu's shadow styles can't reach it. With the
 * content's gap, the space around it matches the menu's padding.
 */
function styleSeparator(hr: HTMLElement): void {
  Object.assign(hr.style, {
    marginBlock: 'calc(var(--c-spacing-sm) - var(--c-spacing-xs))',
    marginInline: '0',
    border: '0',
    borderBlockStart: '1px solid var(--c-color-neutral-border-quiet)',
  });
}

/**
 * An action menu built on craft-popover.
 *
 * The web component is the single source of truth for action-menu behavior.
 * It supports two mutually-compatible modes:
 *
 * 1. **Slot-based** (default / backwards compatible): the consumer slots their
 *    own `invoker`/`content` light-DOM children.
 * 2. **Data-driven**: the consumer sets the `actions` property and the
 *    component renders the full menu itself (default invoker + items),
 *    mirroring the logic that used to live in `ActionMenu.vue` (normalize,
 *    danger-sort, hr/display/link/button rendering).
 *
 * In data-driven mode the generated invoker + content are appended as
 * *light-DOM* children of the host. The generated `slot="content"` element is
 * projected into craft-popover's shadow `.popover-pane`, which provides the
 * container chrome (border/background/shadow/sizing); this component only adds
 * the menu item layout. A consumer-slotted invoker always takes precedence over
 * the generated default.
 *
 * Keyboard support follows the WAI-ARIA APG menu-button pattern (adapted —
 * see `_onContentKeydown` and `_setupContent` for the roving-focus and ARIA
 * trade-offs): on open, focus moves to the search input (`searchable`) or the
 * first item; ArrowDown/ArrowUp move through the items (wrapping) and, from
 * the search input, jump to the first/last item; Home/End jump to the ends;
 * typing while an item is focused returns to the search input; Escape clears
 * the filter first, then closes.
 *
 * @slot invoker - Element that triggers the menu.
 * @slot content - Action items to be rendered in the menu.
 *
 * @fires {CustomEvent<ActionMenuSelectDetail>} craft-select - Emitted when the user
 *   clicks an item. In data-driven mode `event.detail.item` is the
 *   `ActionMenuItemButton` or `ActionMenuItemLink` descriptor; in slot-based
 *   mode it is the clicked `craft-action-item` element.
 */
export default class CraftActionMenu extends CraftPopover {
  static override styles = [
    ...CraftPopover.styles,
    css`
      ::slotted([slot='content']) {
        display: grid;
        /* Keep items within the popover, however wide their content. */
        grid-template-columns: minmax(0, 1fr);
        gap: var(--c-spacing-xs);
        padding: var(--c-spacing-sm);
        font-size: var(--c-text-base);
        font-weight: 400;
      }

      :host([disabled]) ::slotted([slot='invoker']) {
        cursor: not-allowed;
        opacity: 0.5;
        pointer-events: none;
      }

      /* The item dims itself, and would be dimmed twice. */
      :host([submenu][disabled]) ::slotted([slot='invoker']) {
        opacity: 1;
      }

      :host([flattened]) ::slotted([slot='invoker']) {
        display: none !important;
      }

      /* Overrides the closed layer's display: none, and the popover's own. */
      :host([flattened]) .overlay-layer,
      :host([flattened]) .overlay-position,
      :host([flattened]) .popover-pane,
      :host([flattened]) ::slotted([slot='content']) {
        display: contents !important;
      }
    `,
  ];

  /**
   * Data-driven menu items. When provided, the component renders the full menu
   * itself. When `undefined`, the component behaves exactly as the legacy
   * slot-based version.
   *
   * May be either a static array, or a provider function returning the items.
   * When a function is supplied, it is evaluated initially and **re-evaluated
   * each time the menu opens**, so it may return state-dependent items.
   *
   * This is a JS property only (not an attribute) — set it via `.actions` in
   * Lit templates or `el.actions = [...]` imperatively.
   */
  @property({attribute: false}) actions?: ActionMenuActions;

  /** Accessible label for the generated default invoker. */
  @property() label: string = t('Actions');

  /** Icon name for the generated default invoker. */
  @property() icon: string = 'ellipsis';

  /**
   * Disables the menu. When `true`, the popover is prevented from opening
   * (click or keyboard activation of the invoker is a no-op) and `aria-disabled`
   * is applied to the invoker — whether it's the generated default invoker
   * (data-driven mode) or a consumer-slotted one (slot-based mode). The
   * generated `craft-button` invoker is also rendered with its native
   * `disabled` state. Reflected as an attribute so `:host([disabled])` styling
   * applies. Defaults to `false`.
   */
  @property({type: Boolean, reflect: true}) disabled = false;

  /**
   * Adds a search input to the top of the menu content that filters items as
   * the user types. Works in both slot-based and data-driven modes. Items are
   * matched case-insensitively against their text content plus an optional
   * `data-keywords` attribute (the channel for hidden search terms such as
   * handles; populated from the `keywords` descriptor field in data-driven
   * mode). Defaults to `false`.
   */
  @property({type: Boolean, reflect: true}) searchable = false;

  /**
   * Makes this a submenu of the action menu it sits in, opened from a
   * `craft-action-item` slotted as its invoker. It opens beside that item
   * on a click, Enter, Space, the arrow key pointing its way, or a hover, and
   * closes on the opposite arrow key or Escape, returning focus to the item.
   * Choosing one of its items closes the menu around it too.
   *
   * The data-driven `submenu` item type builds one.
   */
  @property({type: Boolean, reflect: true}) submenu = false;

  /**
   * Set on a submenu while the menu around it is searched, which lays its
   * items out in that menu so a search finds them.
   *
   * @internal
   */
  @property({type: Boolean, reflect: true}) flattened = false;

  @queryAssignedElements({slot: 'invoker'})
  protected invokerNodes!: HTMLElement[];

  @queryAssignedElements({slot: 'content'})
  protected contentNodes!: HTMLElement[];

  private uid: string = uniqueId();

  /** Generated light-DOM invoker (data-driven mode only). */
  private _generatedInvoker: HTMLElement | null = null;

  /** Generated light-DOM content container (data-driven mode only). */
  private _generatedContent: HTMLElement | null = null;

  /** Generated light-DOM search container (only when `searchable`). */
  private _searchContainer: HTMLElement | null = null;

  /** The search input inside {@link _searchContainer}. */
  private _searchInput: HTMLInputElement | null = null;

  /** The search field wrapping {@link _searchInput}. */
  private _searchField: CraftInputSearch | null = null;

  /**
   * Closes the menu when one of its items is clicked.
   *
   * Bound to each item rather than delegated to the container: an item's click
   * doesn't reach the container, so a delegated listener never fires.
   *
   * One shared handler, so re-registering is a no-op — which is what lets
   * {@link _addEventListeners} be re-run whenever the content changes without
   * stacking duplicates that would fire `craft-select` more than once.
   */
  private readonly _onItemClick = (event: Event): void => {
    const item = event.currentTarget as CraftActionItem;

    // An item in a submenu is bound by every menu it sits in, so they all
    // close. Whichever closes last returns focus to the outermost invoker.
    this.open = false;

    // In data-driven mode the 'craft-select' event is dispatched from _renderItem
    // (which has access to the descriptor). For slot-based mode this is the
    // only click handler, so dispatch it here. The menu the item sits in
    // dispatches it, as when no search has flattened its submenu, so a
    // data-driven submenu in a slot-based menu doesn't dispatch it twice.
    if (
      this.actions === undefined &&
      item.closest('craft-action-menu') === this
    ) {
      this._dispatchChange(item);
    }
  };

  /**
   * Watches the slotted content for items arriving or leaving.
   *
   * `slotchange` only fires when the slot's *assigned* nodes change, and a
   * framework rendering the list reactively adds items inside the node that's
   * already assigned — so nothing would tell us to bind them.
   */
  private _contentObserver?: MutationObserver;

  private _addEventListeners() {
    const content = this.contentNodes[0];
    if (!content) return;

    this._bindContent(content);
    this._observeContent(content);
  }

  private _observeContent(content: HTMLElement): void {
    this._contentObserver?.disconnect();
    this._contentObserver = new MutationObserver(() =>
      this._bindContent(content)
    );
    this._contentObserver.observe(content, {childList: true, subtree: true});
  }

  /** Listens for clicks on the content's items, and styles its separators. */
  private _bindContent(content: HTMLElement): void {
    content
      .querySelectorAll<CraftActionItem>('craft-action-item')
      .forEach((item) => {
        // Opening a submenu leaves the menu open.
        if (!isSubmenuInvoker(item)) {
          item.addEventListener('click', this._onItemClick);
        }
      });
    content.querySelectorAll<HTMLElement>('hr').forEach(styleSeparator);
  }

  private _dispatchChange(
    item: ActionMenuItemButton | ActionMenuItemLink | CraftActionItem
  ): void {
    this.dispatchEvent(
      new CustomEvent<ActionMenuSelectDetail>('craft-select', {
        bubbles: true,
        composed: true,
        detail: {item} as ActionMenuSelectDetail,
      })
    );
  }

  private _setupInvoker() {
    const firstInvoker = this.invokerNodes[0];
    if (firstInvoker) {
      // Keep an invoker's own ID, which a tooltip may point to.
      if (!firstInvoker.id) {
        firstInvoker.id = `invoker-${this.uid}`;
      }
      firstInvoker.setAttribute('aria-controls', `content-${this.uid}`);
    }
    this._syncInvokerDisabled();
    this._syncSubmenuInvoker();
  }

  /** The submenu invoker {@link _onSubmenuInvokerClick} is bound to. */
  private _submenuInvoker: HTMLElement | null = null;

  /**
   * Marks a submenu's invoker as one, and has it open the submenu rather
   * than toggle it, so a click on an item a hover has already opened keeps it
   * open.
   */
  private _syncSubmenuInvoker(): void {
    const invoker = this.submenu ? (this.invokerNodes[0] ?? null) : null;

    if (invoker !== this._submenuInvoker) {
      this._submenuInvoker?.removeEventListener(
        'click',
        this._onSubmenuInvokerClick
      );
      invoker?.addEventListener('click', this._onSubmenuInvokerClick);
      this._submenuInvoker = invoker;

      // A `craft-action-item` host has no box of its own, so the submenu is
      // placed against its button. The item stays the invoker.
      this.anchor = invoker
        ? {
            getBoundingClientRect: () =>
              (
                invoker.shadowRoot?.querySelector('[part="control"]') ?? invoker
              ).getBoundingClientRect(),
            contextElement: invoker,
          }
        : undefined;
    }

    const item = invoker as Partial<CraftActionItem> | null;
    if (item && 'submenu' in item) {
      item.submenu = true;
      item.expanded = this.open;
      item.disabled = this.disabled;
    }
  }

  private _onSubmenuInvokerClick = (): void => {
    if (this.disabled) {
      return;
    }

    if (this.open) {
      this._focusFirstItem();
    } else {
      this.open = true;
    }
  };

  /** Hover timing shared with the other submenus. */
  private _hoverIntent: HoverIntentMember = {
    element: this,
    setOpen: (open) => {
      if (open && !this.open && !this.disabled) {
        this._openedByHover = true;
        this.open = true;
      } else if (!open && this.open) {
        this.open = false;
      }
    },
    overlayRect: () =>
      this.shadowRoot
        ?.querySelector<HTMLElement>('.popover-pane')
        ?.getBoundingClientRect(),
  };

  /**
   * Whether a hover opened the submenu, which leaves focus where it is
   * rather than moving it in.
   */
  private _openedByHover = false;

  /**
   * Bound to the host, so moving from the invoker into the open submenu
   * counts as staying: the submenu's content is part of it, wherever its pane
   * is painted.
   */
  private _onSubmenuMouseEnter = (): void => {
    if (this.submenu && !this.flattened && !this.disabled) {
      submenuHoverIntent.requestOpen(this._hoverIntent);
    }
  };

  private _onSubmenuMouseLeave = (): void => {
    if (this.submenu) {
      submenuHoverIntent.requestClose(this._hoverIntent);
    }
  };

  override connectedCallback(): void {
    super.connectedCallback();
    this.addEventListener('mouseenter', this._onSubmenuMouseEnter);
    this.addEventListener('mouseleave', this._onSubmenuMouseLeave);
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();
    this.removeEventListener('mouseenter', this._onSubmenuMouseEnter);
    this.removeEventListener('mouseleave', this._onSubmenuMouseLeave);
    submenuHoverIntent.remove(this._hoverIntent);
    this._listenForOutsidePress(false);
  }

  /** The submenus in this menu's content, at any depth. */
  private _submenus(): CraftActionMenu[] {
    const content = this._getContentNode();

    return content
      ? Array.from(
          content.querySelectorAll<CraftActionMenu>('craft-action-menu')
        ).filter((menu) => menu.submenu)
      : [];
  }

  /**
   * Whether a press began outside this menu while one of its submenus was
   * open. The submenu closes on that press and claims it, which would leave
   * this menu open, so this menu closes itself.
   */
  private _closeOnPress = false;

  private _onDocumentPointerDown = (event: PointerEvent): void => {
    const path = event.composedPath();
    const invoker = this.invoker;

    this._closeOnPress =
      !path.includes(this) &&
      !(invoker && path.includes(invoker)) &&
      this._submenus().some((menu) => menu.open);
  };

  private _onDocumentPointerUp = (): void => {
    if (this._closeOnPress) {
      this._closeOnPress = false;
      // After the submenu's own handling of the press, as the popover waits.
      setTimeout(() => {
        this.open = false;
      });
    }
  };

  /**
   * A submenu with no room beside its item, on either side, opens below it
   * instead, over the menu it came from, rather than off the screen.
   *
   * Beside its item, it overlaps the menu it came from, and its first item
   * lines up with the item that opened it.
   */
  protected override _popperModifiers() {
    if (!this.submenu) {
      return [];
    }

    return [
      {
        name: 'offset',
        options: {
          offset: ({
            placement,
            reference,
          }: {
            placement: string;
            reference: {x: number; width: number};
          }): [number, number] => {
            const side = placement.split('-')[0];
            if (side !== 'left' && side !== 'right') {
              return [0, this.distance];
            }

            return [
              -this._firstItemInset(),
              this._besideDistance(side, reference),
            ];
          },
        },
      },
      {
        name: 'flip',
        options: {
          padding: VIEWPORT_MARGIN,
          fallbackPlacements: ['left-start', 'bottom-start', 'top-start'].map(
            (placement) => placementForDirection(placement, this)
          ),
        },
      },
    ];
  }

  /**
   * How far the first item sits below the top of the pane: the pane's border
   * plus the content's padding.
   */
  private _firstItemInset(): number {
    const pane = this.shadowRoot?.querySelector<HTMLElement>('.popover-pane');
    const content = this._getContentNode();

    return (
      (pane ? parseFloat(getComputedStyle(pane).borderTopWidth) || 0 : 0) +
      (content ? parseFloat(getComputedStyle(content).paddingTop) || 0 : 0)
    );
  }

  /**
   * The distance from the item that opens the submenu that puts the submenu
   * {@link SUBMENU_OVERLAP} pixels over the edge of the menu it's in.
   */
  private _besideDistance(
    side: 'left' | 'right',
    reference: {x: number; width: number}
  ): number {
    const pane = menuAround(this)
      ?.shadowRoot?.querySelector<HTMLElement>('.popover-pane')
      ?.getBoundingClientRect();
    if (!pane) {
      return this.distance;
    }

    // The item sits inside the menu's padding and border.
    const gap =
      side === 'right'
        ? pane.right - (reference.x + reference.width)
        : reference.x - pane.left;

    return gap - SUBMENU_OVERLAP;
  }

  /** Watches presses while the outermost menu of a set of submenus is open. */
  private _listenForOutsidePress(listen: boolean): void {
    const root = document.documentElement;

    if (listen && !this.submenu) {
      root.addEventListener('pointerdown', this._onDocumentPointerDown, true);
      root.addEventListener('pointerup', this._onDocumentPointerUp, true);
    } else {
      root.removeEventListener(
        'pointerdown',
        this._onDocumentPointerDown,
        true
      );
      root.removeEventListener('pointerup', this._onDocumentPointerUp, true);
      this._closeOnPress = false;
    }
  }

  /**
   * Renders this menu's items whose first render is waiting for it to open,
   * so they have their size and button by the time they show.
   */
  private _renderItemsNow(): void {
    this.querySelectorAll<CraftActionItem>('craft-action-item').forEach(
      (item) => {
        if (ownerMenu(item) === this) {
          item.renderNow?.();
        }
      }
    );
  }

  /**
   * Reflect `disabled` onto the current invoker (slotted or generated) as
   * `aria-disabled`, so the popover (which checks `disabled` and
   * `aria-disabled` before toggling open) refuses to open, and assistive
   * tech announces the invoker as disabled. Runs for both slot-based and
   * data-driven modes — a consumer-slotted invoker doesn't otherwise know
   * about the host's `disabled` state.
   */
  private _syncInvokerDisabled(): void {
    const invoker = this.invokerNodes[0];
    if (!invoker) return;

    if (this.disabled) {
      invoker.setAttribute('aria-disabled', 'true');
    } else {
      invoker.removeAttribute('aria-disabled');
    }

    // An invoker that hasn't rendered yet may write its own `aria-disabled`
    // when it does, so apply ours again after that.
    const element = invoker as Partial<ReactiveElement>;
    if (element.updateComplete && !element.hasUpdated) {
      void element.updateComplete.then(() => this._syncInvokerDisabled());
    }
  }

  private _setupContent() {
    const firstContent = this.contentNodes[0];
    if (firstContent) {
      firstContent.setAttribute('id', `content-${this.uid}`);
      // Deliberately NOT `role="menu"`/`role="menuitem"` (WAI-ARIA APG menu
      // pattern): each `craft-action-item` is its own shadow host, so a
      // `menu` container here couldn't own `menuitem` children across the
      // shadow boundaries without nesting them inside the items' internal
      // (already interactive) buttons/links — and a search input isn't valid
      // inside a `menu` either. Native button/link semantics are the
      // semantically-safe fallback; the *keyboard behavior* still follows
      // the APG menu pattern (see `_onContentKeydown`).
      firstContent.setAttribute('role', 'none');
    }
    this._wireContentKeydown();
  }

  protected override _setupOverlay() {
    super._setupOverlay();
    this._setupInvoker();
    this._setupContent();
    this._addEventListeners();
  }

  protected override _teardownOverlay() {
    this._contentObserver?.disconnect();
    this._contentObserver = undefined;
    super._teardownOverlay();
  }

  // The pane can show before this update's `firstUpdated()` or `updated()`
  // adds the search input, so focus waits for the update to finish.
  protected override _overlayShown() {
    super._overlayShown();
    void this.updateComplete.then(this._onOverlayShow);
  }

  override firstUpdated(changed: PropertyValues) {
    super.firstUpdated(changed);
    // craft-popover owns the shadow render, so wire the invoker slotchange
    // listener imperatively rather than overriding render().
    this.shadowRoot
      ?.querySelector<HTMLSlotElement>('slot[name="invoker"]')
      ?.addEventListener('slotchange', this._onInvokerSlotChange);
    this.shadowRoot
      ?.querySelector<HTMLSlotElement>('slot[name="content"]')
      ?.addEventListener('slotchange', this._onContentSlotChange);
    this._syncSearchInput();
  }

  /**
   * Generate/refresh the light-DOM invoker + content before each render when in
   * data-driven mode. Doing this in `willUpdate` (synchronously, before
   * `updateComplete` resolves) ensures the nodes exist by the time the
   * popover binds its invoker after the first render.
   */
  protected override willUpdate(changed: PropertyValues): void {
    super.willUpdate(changed);

    // Prevent opening while disabled, regardless of slot-based vs data-driven
    // mode — a consumer-slotted invoker shouldn't be able to open the menu
    // either.
    if (changed.has('open') && this.open && this.disabled) {
      this.open = false;
      return;
    }

    if (changed.has('submenu') && this.submenu) {
      // Beside the item that opens it, mirrored in RTL by the popover. It
      // takes no `aria-expanded` on its invoker's host, which has no role to
      // carry it; the item puts it on its own button instead. Clicks open it
      // rather than toggle it (see `_onSubmenuInvokerClick`).
      this.placement = 'right-start';
      this.withoutInvokerAria = true;
      this.manual = true;
    }

    // Before the popover's `updated()` shows and positions the pane. Items in
    // any of its content slots may be waiting; submenus render their own, but
    // the items that open them are this menu's.
    if (changed.has('open') && this.open) {
      this._renderItemsNow();

      if (this.submenu) {
        // Clear of the padding and border of the menu it opens from, so the
        // two panes sit side by side rather than overlapping.
        const parentContent = this.parentElement;
        const inset = parentContent
          ? parseFloat(getComputedStyle(parentContent).paddingInlineEnd) || 0
          : 0;
        this.distance = inset + 1;
      }
    }

    if (this.actions === undefined) {
      // Slot-based mode — tear down anything we previously generated.
      this._removeGeneratedNodes();
      return;
    }

    // Re-evaluate a provider function each time the menu opens (before the
    // popover's `updated()` shows it), so it can return state-dependent items.
    const openingWithProvider =
      changed.has('open') && this.open && this._hasActionsProvider();

    if (
      changed.has('actions') ||
      changed.has('label') ||
      changed.has('icon') ||
      changed.has('disabled') ||
      openingWithProvider ||
      !this._generatedContent
    ) {
      this._renderDataDrivenMenu();
    }
  }

  /**
   * Re-point the popover at the freshly generated light-DOM nodes and
   * re-apply aria wiring + item listeners. Runs after the light-DOM children
   * are in place.
   */
  protected override updated(changed: PropertyValues): void {
    super.updated(changed);

    if (changed.has('disabled')) {
      this._syncInvokerDisabled();
    }

    if (
      changed.has('disabled') ||
      (changed.has('open') && changed.get('open') !== undefined)
    ) {
      this._syncSubmenuInvoker();
    }

    if (changed.has('open') && changed.get('open') !== undefined) {
      this._listenForOutsidePress(this.open);
    }

    if (changed.has('open') && !this.open && changed.get('open')) {
      // The menu just closed — clear the search filter for the next open.
      // A search closes the submenus it flattens, and the menu searching
      // them owns their filter until the search is cleared.
      if (!this.flattened) {
        this._resetSearchFilter();
      }

      // After the popover has returned focus, so a submenu closing with focus
      // in it doesn't send focus back to its invoker in this closed menu.
      for (const menu of this._submenus()) {
        menu.open = false;
      }

      this._openedByHover = false;
      submenuHoverIntent.notifyClosed(this._hoverIntent);
    }

    if (changed.has('searchable')) {
      this._syncSearchInput();
    }

    if (this.actions === undefined) {
      return;
    }

    // After an on-open provider re-evaluation (done in `willUpdate`), the
    // generated content node is reused (only its children are swapped), so we
    // just need to (re)bind click listeners to the freshly created items.
    if (changed.has('open') && this.open && this._hasActionsProvider()) {
      this._setupContent();
      this._addEventListeners();
    }

    if (changed.has('actions') || changed.has('label') || changed.has('icon')) {
      this._rewireGeneratedMenu();
    }
  }

  /**
   * Re-point the popover at the freshly generated light-DOM nodes and
   * re-apply aria wiring + item listeners. Shared by the `actions`/`label`/
   * `icon` change path and the on-open provider re-evaluation path.
   */
  private _rewireGeneratedMenu(): void {
    this._syncInvoker();
    this._setupInvoker();
    this._setupContent();
    this._addEventListeners();
  }

  /**
   * Whether the consumer has slotted their own invoker. A consumer-provided
   * invoker always overrides the generated default.
   */
  private _hasSlottedInvoker(): boolean {
    return Array.from(this.children).some(
      (child) => child.slot === 'invoker' && child !== this._generatedInvoker
    );
  }

  private _removeGeneratedNodes(): void {
    if (this._generatedInvoker?.isConnected) {
      this._generatedInvoker.remove();
    }
    if (this._generatedContent?.isConnected) {
      this._generatedContent.remove();
    }
    this._generatedInvoker = null;
    this._generatedContent = null;
  }

  /**
   * Normalize actions: default the `type`, default the `label`.
   */
  private _normalizeActions(actions: ActionMenuItem[]): ActionMenuItem[] {
    return actions.map((action): ActionMenuItem => {
      // A submenu normalizes its own items when it renders them.
      if (
        action.type === 'hr' ||
        action.type === 'display' ||
        action.type === 'submenu'
      ) {
        return action;
      }

      // Groups are one level deep, so normalizing their members is enough.
      if (action.type === 'group') {
        return {
          ...action,
          items: this._normalizeActions(
            action.items
          ) as ActionMenuItemGroup['items'],
        };
      }

      if ('href' in action && action.href) {
        return {
          ...action,
          type: 'link',
          label: action.label ?? '',
        } as ActionMenuItemLink;
      }

      return {
        ...action,
        type: action.type ?? 'button',
        label: action.label ?? '',
      } as ActionMenuItemButton;
    });
  }

  /**
   * Sort so `variant === 'danger'` items move to the bottom (stable).
   */
  private _sortActions(actions: ActionMenuItem[]): ActionMenuItem[] {
    // A group sorts within itself: pulling a danger item out of its group and
    // down to the menu's end would file it under the wrong heading.
    const sorted = actions.map((action) =>
      action.type === 'group'
        ? {
            ...action,
            items: this._sortActions(
              action.items
            ) as ActionMenuItemGroup['items'],
          }
        : action
    );

    return sorted.sort((a, b) => {
      const aDanger = 'variant' in a && a.variant === Variant.Danger ? 1 : 0;
      const bDanger = 'variant' in b && b.variant === Variant.Danger ? 1 : 0;
      return aDanger - bDanger;
    });
  }

  /**
   * Forward arbitrary item props (e.g. `action`, `feedback`, `confirm`) onto a
   * `craft-action-item`, excluding the descriptor-only keys we handle directly.
   */
  private _applyItemProps(
    el: CraftActionItem,
    action: ActionMenuItemButton | ActionMenuItemLink
  ): void {
    const reserved = new Set([
      'type',
      'label',
      'onClick',
      'href',
      'keywords',
      // Read-only on Element. Server-built descriptors carry it, and assigning
      // it throws mid-render, which leaves the whole menu blank.
      'attributes',
    ]);
    for (const [key, value] of Object.entries(action)) {
      if (reserved.has(key) || value === undefined) {
        continue;
      }
      // Assign as a JS property so object values (action/feedback/shortcut)
      // are passed through, not stringified. Guarded: one unwritable key must
      // not take the rest of the menu down with it.
      try {
        (el as unknown as Record<string, unknown>)[key] = value;
      } catch {
        // Not a settable property on the item — skip it.
      }
    }
  }

  /**
   * A submenu item as a nested `craft-action-menu`, opened from an item in
   * this one. It renders its own items, from the descriptor's `items`.
   */
  private _renderSubmenu(action: ActionMenuItemSubmenu): CraftActionMenu {
    const menu = document.createElement('craft-action-menu');
    menu.submenu = true;
    menu.disabled = !!action.disabled;
    menu.hidden = !!action.hidden;

    const invoker = document.createElement('craft-action-item');
    invoker.slot = 'invoker';
    invoker.icon = action.icon ?? null;
    invoker.iconColor = action.iconColor ?? null;
    invoker.textContent = action.label;
    if (action.keywords) {
      invoker.setAttribute('data-keywords', action.keywords);
    }
    // Slotted before the submenu first renders, so it never builds an invoker
    // of its own.
    menu.append(invoker);
    menu.actions = action.items;

    return menu;
  }

  private _renderItem(action: ActionMenuItem): Node | null {
    if (action.type === 'submenu') {
      return this._renderSubmenu(action);
    }

    if (action.type === 'group') {
      // A fragment, not a wrapper element: members stay siblings of ungrouped
      // items so roving focus and the search filter keep treating them alike.
      const fragment = document.createDocumentFragment();

      if (action.heading) {
        const heading = document.createElement('div');
        heading.className = 'action-menu__heading';
        heading.textContent = action.heading;
        // Presentational: it labels the items visually but must never take
        // focus or be matched by the item selector.
        heading.setAttribute('role', 'presentation');
        // Styled like a nav heading.
        Object.assign(heading.style, {
          paddingBlock: 'var(--c-spacing-xs)',
          // Inline start where the items' labels do: past their 1px border,
          // inline padding, and the label's own margin.
          paddingInline:
            'calc(var(--c-spacing-sm) * 2 + 1px) var(--c-spacing-md)',
          fontSize: 'var(--c-text-sm)',
          fontWeight: 'bold',
        });
        fragment.appendChild(heading);
      }

      for (const member of action.items) {
        const node = this._renderItem(member);
        if (node) {
          fragment.appendChild(node);
        }
      }

      return fragment;
    }

    if (action.type === 'hr') {
      const hr = document.createElement('hr');
      hr.className = 'action-menu__separator';
      styleSeparator(hr);
      return hr;
    }

    if (action.type === 'display') {
      return typeof action.node === 'function' ? action.node() : action.node;
    }

    const item = document.createElement('craft-action-item') as CraftActionItem;

    if (action.type === 'link') {
      item.href = action.href;
    }

    this._applyItemProps(item, action);

    // Hidden search terms for the `searchable` filter (same channel consumers
    // use directly in slot-based mode).
    if (action.keywords) {
      item.setAttribute('data-keywords', action.keywords);
    }

    if (action.label) {
      item.textContent = action.label;
    }

    if (typeof action.onClick === 'function') {
      const onClick = action.onClick;
      item.addEventListener('click', (event) => onClick(event));
    }

    item.addEventListener('click', () => this._dispatchChange(action));

    return item;
  }

  /**
   * Resolve the `actions` property to a concrete array. When a provider
   * function is supplied it is invoked here, so callers get fresh,
   * state-dependent items at the moment of resolution (initial render + each
   * open).
   */
  private _resolveActions(): ActionMenuItem[] {
    if (typeof this.actions === 'function') {
      return this.actions();
    }
    return this.actions ?? [];
  }

  /** Whether the `actions` property is a provider function. */
  private _hasActionsProvider(): boolean {
    return typeof this.actions === 'function';
  }

  /**
   * Build (or rebuild) the light-DOM invoker + content for data-driven mode.
   */
  private _renderDataDrivenMenu(): void {
    const actions = this._sortActions(
      this._normalizeActions(this._resolveActions())
    );

    // --- Invoker ---------------------------------------------------------
    if (this._hasSlottedInvoker()) {
      // Consumer-provided invoker wins; drop any generated one.
      if (this._generatedInvoker?.isConnected) {
        this._generatedInvoker.remove();
      }
      this._generatedInvoker = null;
    } else {
      if (!this._generatedInvoker) {
        const invoker = document.createElement('craft-button');
        invoker.setAttribute('slot', 'invoker');
        invoker.setAttribute('type', 'button');
        invoker.setAttribute('icon', '');
        invoker.setAttribute('size', 'small');
        invoker.setAttribute('inherit', 'true');
        invoker.setAttribute('variant', 'plain');
        this._generatedInvoker = invoker;
        this.appendChild(invoker);
      }
      // Keep the disabled state in sync with the host's `disabled` property.
      (this._generatedInvoker as HTMLButtonElement).disabled = this.disabled;
      this._generatedInvoker.toggleAttribute('disabled', this.disabled);
      // Keep the icon/label in sync.
      render(
        html`<craft-icon
          name="${this.icon}"
          label="${this.label}"
        ></craft-icon>`,
        this._generatedInvoker
      );
    }

    // --- Content ---------------------------------------------------------
    if (!this._generatedContent) {
      const content = document.createElement('div');
      content.setAttribute('slot', 'content');
      this._generatedContent = content;
      this.appendChild(content);
    }

    // Render items imperatively (display items can be arbitrary Nodes).
    const content = this._generatedContent;
    content.replaceChildren();
    for (const action of actions) {
      const node = this._renderItem(action);
      if (node) {
        content.appendChild(node);
      }
    }

    // Set headings off from the items above them, as the global nav's group
    // headings are. Inline, like the rest of their styling, so it's decided
    // here rather than by a :first-child rule the shadow root can't apply.
    let followsItem = false;
    for (const child of content.children) {
      if (child.classList.contains('action-menu__heading')) {
        (child as HTMLElement).style.marginBlockStart = followsItem
          ? 'var(--c-spacing-md)'
          : '';
      } else if (
        child.tagName === 'CRAFT-ACTION-ITEM' ||
        child.tagName === 'CRAFT-ACTION-MENU'
      ) {
        followsItem = true;
      }
    }

    // `replaceChildren()` dropped the search input — re-insert it.
    this._syncSearchInput();
  }

  /** Selector matching the items the search filter considers. */
  private static readonly _filterableItemsSelector =
    'craft-action-item, li, button';

  /** The current light-DOM content container (generated or consumer-slotted). */
  private _getContentNode(): HTMLElement | null {
    if (this._generatedContent) {
      return this._generatedContent;
    }
    return (
      (Array.from(this.children).find((child) => child.slot === 'content') as
        | HTMLElement
        | undefined) ?? null
    );
  }

  /**
   * Ensure the search input is (or isn't) the first child of the current
   * content node. The input lives in the *light-DOM* content container —
   * mirroring how `_renderDataDrivenMenu` manages generated nodes — so it
   * works the same in both modes.
   */
  private _syncSearchInput(): void {
    const content = this._getContentNode();

    // Keyboard navigation applies with or without the search input.
    this._wireContentKeydown();

    if (!this.searchable || !content) {
      if (this._searchContainer?.isConnected) {
        this._searchContainer.remove();
      }
      // Un-hide anything a previous filter hid.
      if (content) {
        this._clearFilterAttributes(content);
      }
      return;
    }

    if (!this._searchContainer) {
      this._searchContainer = this._buildSearchContainer();
    }

    if (content.firstElementChild !== this._searchContainer) {
      content.prepend(this._searchContainer);
    }
  }

  /** Build the light-DOM search container (input + scoped style rules). */
  private _buildSearchContainer(): HTMLElement {
    const container = document.createElement('div');
    container.className = 'action-menu__search';

    // The container lives in light DOM (inside the slotted content node), so
    // the shadow `::slotted()` selector can't reach it — ship the input
    // styling and the `data-search-hidden` rule in a light-DOM <style>.
    const style = document.createElement('style');
    style.textContent = `
      craft-action-menu [data-search-hidden] {
        display: none !important;
      }
      craft-action-menu .action-menu__search {
        padding: var(--c-spacing-sm);
      }
      craft-action-menu .action-menu__search input::placeholder {
        color: var(--c-form-control-placeholder);
        opacity: 1;
      }
    `;
    container.appendChild(style);

    const input = document.createElement('input');
    input.setAttribute('aria-label', t('Search'));
    input.addEventListener('input', () => {
      this._applySearchFilter(input.value);
    });
    input.addEventListener('keydown', this._onSearchKeydown);

    // craft-input-search uses the provided input rather than creating its own.
    const field = document.createElement('craft-input-search');
    field.setAttribute('size', 'small');
    input.slot = 'input';
    field.append(input);
    container.appendChild(field);

    this._searchInput = input;
    this._searchField = field;
    return container;
  }

  private _onSearchKeydown = (event: KeyboardEvent): void => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      // Move from the search input into the items (Down → first navigable
      // item, Up → last). Other keys are left alone so typing keeps
      // filtering.
      const items = this._getNavigableItems();
      if (items.length) {
        event.preventDefault();
        (event.key === 'ArrowDown'
          ? items[0]
          : items[items.length - 1]
        )?.focus();
      }
      return;
    }

    // Escape in a search with a value is left to craft-input-search, which
    // clears the field and keeps the key from closing the menu.
    if (event.key === 'Enter') {
      // Don't submit a surrounding form from the search input.
      event.preventDefault();
    }
  };

  /** The filterable items in the content node (excluding the search UI). */
  private _getFilterableItems(content: HTMLElement): HTMLElement[] {
    return Array.from(
      content.querySelectorAll<HTMLElement>(
        CraftActionMenu._filterableItemsSelector
      )
    ).filter((el) => {
      if (this._searchContainer?.contains(el) || ownerMenu(el) !== this) {
        return false;
      }
      // Only top-level items — e.g. skip a button nested inside a matched <li>.
      const ancestor = el.parentElement?.closest(
        CraftActionMenu._filterableItemsSelector
      );
      return !ancestor || !content.contains(ancestor);
    });
  }

  /**
   * Case-insensitively substring-match `value` against the item's text content
   * plus its optional `data-keywords` attribute (the channel for hidden search
   * terms such as handles).
   */
  private _itemMatchesSearch(item: HTMLElement, value: string): boolean {
    const haystack = `${item.textContent ?? ''} ${
      item.getAttribute('data-keywords') ?? ''
    } ${this._submenuLabels(item)}`.toLowerCase();
    return haystack.includes(value);
  }

  /**
   * The labels of the submenus `item` was flattened out of, so searching for
   * a submenu's name finds everything in it.
   */
  private _submenuLabels(item: HTMLElement): string {
    const labels: string[] = [];

    for (
      let menu = item.closest('craft-action-menu');
      menu && menu !== this;
      menu = menuAround(menu)
    ) {
      const invoker = menu.invoker;
      if (invoker) {
        labels.push(
          `${invoker.textContent ?? ''} ${
            invoker.getAttribute('data-keywords') ?? ''
          }`
        );
      }
    }

    return labels.join(' ');
  }

  /**
   * Lays the submenus' items out in this menu while it's searched, so a
   * search finds them, and puts them back when it isn't.
   */
  private _flattenSubmenus(flatten: boolean): void {
    for (const menu of this._submenus()) {
      // A disabled submenu can't be opened, so a search doesn't reveal what's
      // in it either.
      if (flatten && this._inDisabledSubmenu(menu)) {
        continue;
      }
      if (flatten) {
        menu.open = false;
      }
      menu.flattened = flatten;
    }

    if (flatten) {
      this._renderItemsNow();
    }
  }

  /** Whether `menu`, or a submenu of this menu around it, is disabled. */
  private _inDisabledSubmenu(menu: CraftActionMenu): boolean {
    for (
      let current: CraftActionMenu | null = menu;
      current && current !== this;
      current = menuAround(current)
    ) {
      if (current.disabled) {
        return true;
      }
    }
    return false;
  }

  /**
   * Toggle `data-search-hidden` on non-matching items. A dedicated attribute
   * (hidden via the light-DOM style rule) is used instead of `hidden` or a
   * class so the filter never clobbers consumer-controlled visibility — items
   * the consumer has hidden stay hidden regardless of the filter.
   */
  private _applySearchFilter(rawValue: string): void {
    const content = this._getContentNode();
    if (!content) {
      return;
    }

    const value = rawValue.trim().toLowerCase();
    if (!value) {
      // Unflattened submenus' items aren't this menu's to filter anymore, so
      // clear them all rather than only the ones it filters.
      this._clearFilterAttributes(content);
      return;
    }
    this._flattenSubmenus(true);

    for (const item of this._getFilterableItems(content)) {
      if (this._itemMatchesSearch(item, value)) {
        item.removeAttribute('data-search-hidden');
      } else {
        item.setAttribute('data-search-hidden', '');
      }
    }
  }

  private _clearFilterAttributes(content: HTMLElement): void {
    content
      .querySelectorAll('[data-search-hidden]')
      .forEach((el) => el.removeAttribute('data-search-hidden'));
    this._flattenSubmenus(false);
  }

  /** Clear the search input and un-hide all items (runs when the menu closes). */
  private _resetSearchFilter(): void {
    if (this._searchField) {
      this._searchField.value = '';
    }
    const content = this._getContentNode();
    if (content) {
      this._clearFilterAttributes(content);
    }
  }

  /**
   * Initial focus once the overlay is fully shown: the search input when
   * `searchable`, otherwise the first navigable item. The Disclosure example
   * leaves focus on the button; moving it in is deliberate, so the arrow keys
   * work straight away. Closing with focus in the menu returns it to the
   * invoker.
   */
  private _onOverlayShow = (): void => {
    if (!this.open) {
      return;
    }
    // A submenu a hover opened leaves focus where it is, as menus do.
    if (this._openedByHover) {
      this._openedByHover = false;
      return;
    }
    if (this.searchable) {
      this._searchInput?.focus();
      return;
    }

    this._focusFirstItem();
  };

  private _focusFirstItem(): void {
    // Items a provider has just rebuilt have no button to delegate focus to
    // until they render.
    const item = this._getNavigableItems()[0];
    if (item?.hasUpdated === false) {
      void item.updateComplete.then(() => {
        if (this.open) {
          item.focus();
        }
      });
    } else {
      item?.focus();
    }
  }

  /**
   * The keyboard-navigable items: this menu's `craft-action-item` elements
   * that are not consumer-hidden (`hidden`) or filtered out
   * (`data-search-hidden`), themselves or in a submenu a search flattened.
   * A submenu's items are its own, but the item that opens it is this menu's,
   * unless a search has flattened it. Disabled ones are included, so they're
   * announced as unavailable rather than passed over. Recomputed on every
   * keystroke, since the search filter changes the set.
   */
  private _getNavigableItems(): CraftActionItem[] {
    const content = this._getContentNode();
    if (!content) {
      return [];
    }
    return Array.from(
      content.querySelectorAll<CraftActionItem>('craft-action-item')
    ).filter((item) => {
      if (
        ownerMenu(item) !== this ||
        (isSubmenuInvoker(item) &&
          (item.parentElement as CraftActionMenu).flattened)
      ) {
        return false;
      }
      const hidden = item.closest('[hidden], [data-search-hidden]');
      return !hidden || !content.contains(hidden);
    });
  }

  /**
   * Attach the keyboard-navigation handler to the current content node.
   * Idempotent — `addEventListener` dedupes an identical listener — so it is
   * safe to call from every content (re)wiring path.
   */
  private _wireContentKeydown(): void {
    this._getContentNode()?.addEventListener('keydown', this._onContentKeydown);
  }

  /**
   * Keyboard navigation between items (WAI-ARIA APG menu pattern, adapted):
   *
   * - ArrowDown/ArrowUp move to the next/previous navigable item and *wrap*
   *   at the ends (the APG-recommended behavior).
   * - Home/End jump to the first/last navigable item.
   * - In searchable mode, printable characters and Backspace return focus to
   *   the search input and apply the keystroke there, so filtering continues
   *   seamlessly (this includes Space — a search query may contain one).
   * - Enter/Space activation is otherwise left to the item's internal native
   *   button; Space on *link* items is wired manually since links don't
   *   activate on Space.
   * - Escape bubbles to the popover, which closes the menu and returns focus
   *   to the invoker.
   *
   * Keydown events from inside an item's shadow root are composed and
   * retarget to the `craft-action-item` host, so a single listener on the
   * light-DOM content container sees every item's keys.
   */
  private _onContentKeydown = (event: KeyboardEvent): void => {
    // The search input has its own keydown handling.
    if (this._searchContainer?.contains(event.target as Node)) {
      return;
    }

    const currentItem =
      (event.target as HTMLElement | null)?.closest?.('craft-action-item') ??
      null;

    // Keys from a submenu's items reach the menus around it too. Each menu
    // handles only its own.
    if (currentItem && ownerMenu(currentItem) !== this) {
      return;
    }

    const rtl = getComputedStyle(this).direction === 'rtl';
    const intoSubmenu = rtl ? 'ArrowLeft' : 'ArrowRight';
    const outOfSubmenu = rtl ? 'ArrowRight' : 'ArrowLeft';

    // Space too, which a searchable menu would otherwise send to its search
    if (
      (event.key === intoSubmenu || event.key === ' ') &&
      currentItem &&
      isSubmenuInvoker(currentItem)
    ) {
      const submenu = currentItem.parentElement as CraftActionMenu;
      if (!submenu.flattened && !submenu.disabled) {
        event.preventDefault();
        submenu._onSubmenuInvokerClick();
      }
      return;
    }

    if (
      event.key === outOfSubmenu &&
      this.submenu &&
      !this.flattened &&
      currentItem
    ) {
      // Focus is in the content, so the popover returns it to the item that
      // opened the submenu.
      event.preventDefault();
      this.open = false;
      return;
    }

    const items = this._getNavigableItems();
    const currentIndex = currentItem ? items.indexOf(currentItem) : -1;

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      if (!items.length) {
        return;
      }
      event.preventDefault();
      let next: number;
      if (event.key === 'ArrowDown') {
        next = currentIndex === -1 ? 0 : (currentIndex + 1) % items.length;
      } else {
        next =
          currentIndex === -1
            ? items.length - 1
            : (currentIndex - 1 + items.length) % items.length;
      }
      items[next]?.focus();
      return;
    }

    if (event.key === 'Home' || event.key === 'End') {
      if (!items.length) {
        return;
      }
      event.preventDefault();
      (event.key === 'Home' ? items[0] : items[items.length - 1])?.focus();
      return;
    }

    if (event.key === ' ' && !this.searchable && currentItem?.href) {
      // Links don't activate on Space natively; APG menus do. The item's `<a>`
      // is in its shadow root, so a click on the host alone wouldn't follow it.
      // The link's click still bubbles to the host, where a handler such as
      // `CpLink`'s can turn it into an Inertia visit instead.
      event.preventDefault();
      (
        currentItem.shadowRoot?.querySelector<HTMLElement>('a[href]') ??
        currentItem
      ).click();
      return;
    }

    if (currentItem) {
      this._redirectTypingToSearch(event);
    }
  };

  /**
   * In searchable mode, typing while an item is focused returns focus to the
   * search input and applies the keystroke there (append a printable
   * character, or delete the last one on Backspace).
   */
  private _redirectTypingToSearch(event: KeyboardEvent): void {
    if (!this.searchable || !this._searchInput) {
      return;
    }
    const printable =
      event.key.length === 1 &&
      !event.ctrlKey &&
      !event.metaKey &&
      !event.altKey;
    if (!printable && event.key !== 'Backspace') {
      return;
    }

    event.preventDefault();
    const input = this._searchInput;
    input.focus();
    input.value =
      event.key === 'Backspace'
        ? input.value.slice(0, -1)
        : input.value + event.key;
    this._applySearchFilter(input.value);
  }

  /**
   * (Re)insert the search input when consumer-slotted content arrives or
   * changes after first render (slot-based mode).
   */
  private _onContentSlotChange = (): void => {
    this._syncSearchInput();

    // In slot-based mode the consumer owns the items and may add or remove
    // them at any point — a framework rendering the list reactively does.
    // Binding only at overlay setup would cover whichever items existed then,
    // and later arrivals would stay open on click.
    this._addEventListeners();
  };

  /**
   * When a consumer-slotted invoker arrives (or leaves) after `actions` was
   * set, re-evaluate whether our generated default invoker should exist and
   * re-point the popover accordingly.
   */
  private _onInvokerSlotChange = (): void => {
    if (this.actions === undefined) {
      return;
    }

    const hadGenerated = !!this._generatedInvoker;
    this._renderDataDrivenMenu();
    const hasGenerated = !!this._generatedInvoker;

    if (hadGenerated !== hasGenerated) {
      this._syncInvoker();
      this._setupInvoker();
    }
  };
}

if (!customElements.get('craft-action-menu')) {
  customElements.define('craft-action-menu', CraftActionMenu);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-action-menu': CraftActionMenu;
  }
}
