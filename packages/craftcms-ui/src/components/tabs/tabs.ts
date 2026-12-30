import {html, LitElement, nothing, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';
import hostStyles from '@src/styles/host.styles.js';
import {t} from '@src/utilities/translate.js';
import {uniqueId} from '@src/utilities/unique-id.js';
import type CraftActionMenu from '../action-menu/action-menu.js';
import type {ActionMenuItem} from '../action-menu/action-menu.types.js';
import type {SizeValue} from '@src/constants/size';
import type CraftTab from '../tab/tab.js';
import styles from './tabs.styles.js';

import '../action-menu/action-menu.js';
import '../button/button.js';
import '../icon/icon.js';

/**
 * Where the tab strip sits relative to the panels, in logical terms — so a
 * strip placed at the inline start lands on the left in LTR and on the right
 * in RTL without anything special-casing it.
 */
export const TabsPlacement = {
  BlockStart: 'block-start',
  BlockEnd: 'block-end',
  InlineStart: 'inline-start',
  InlineEnd: 'inline-end',
} as const;

export const tabsPlacements = Object.values(TabsPlacement);

export type TabsPlacementValue =
  (typeof TabsPlacement)[keyof typeof TabsPlacement];

export const TabsAppearance = {
  Line: 'line',
  Fill: 'fill',
} as const;

export const tabsAppearances = Object.values(TabsAppearance);

export type TabsAppearanceValue =
  (typeof TabsAppearance)[keyof typeof TabsAppearance];

/** @deprecated Use {@link TabsPlacement}. */
export const TabsLayout = {
  Horizontal: 'horizontal',
  Vertical: 'vertical',
} as const;

/** @deprecated Use {@link tabsPlacements}. */
export const tabsLayouts = Object.values(TabsLayout);

/** @deprecated Use {@link TabsPlacementValue}. */
export type TabsLayoutValue = (typeof TabsLayout)[keyof typeof TabsLayout];

/** The placements whose strip runs down the block axis, beside the panels. */
const INLINE_PLACEMENTS: readonly TabsPlacementValue[] = [
  TabsPlacement.InlineStart,
  TabsPlacement.InlineEnd,
];

/**
 * Keys that move the selection along the strip, by the axis it runs along. The
 * arrows across it are left to the page.
 */
const NAVIGATION_KEYS = {
  horizontal: new Set(['ArrowLeft', 'ArrowRight', 'Home', 'End']),
  vertical: new Set(['ArrowUp', 'ArrowDown', 'Home', 'End']),
};

/**
 * Slack, in pixels, when deciding whether a tab fits. Sub-pixel layout rounding
 * routinely leaves a row a hair wider than its container, and without this the
 * last tab flickers into the overflow menu on a container that does fit it.
 */
const FIT_TOLERANCE = 1;

/**
 * @summary A tabbed interface: a strip of `<craft-tab>` triggers over a set of
 * panels, only one of which is visible at a time.
 *
 * Tabs and panels are slotted as siblings and paired **by document order** —
 * the first `slot="tab"` child owns the first `slot="panel"` child, and so on.
 * That's what lets a panel be any element (a `<div>`, a `<craft-pane>`, a form
 * section) rather than a wrapper this component defines:
 *
 *     <craft-tabs label="Entry settings">
 *       <craft-tab slot="tab">Content</craft-tab>
 *       <div slot="panel">…</div>
 *       <craft-tab slot="tab">Settings</craft-tab>
 *       <div slot="panel">…</div>
 *     </craft-tabs>
 *
 * A mismatched count logs a warning and leaves the extras inert. The strip
 * owns the `role`/`aria-controls`/`aria-labelledby` wiring, the roving
 * tabindex, arrow/Home/End keyboard navigation, and skipping `disabled` tabs.
 *
 * Selection is a *property*, not slotted state: read or set `selectedIndex`
 * (`selected-index`) rather than toggling `selected` on a tab, which the strip
 * owns and will overwrite.
 *
 * ## External-panel mode
 *
 * A strip can drive panels it doesn't slot. Give every tab a `controls`
 * naming its panel's `id` and the strip drives those panels in place —
 * toggling Craft's `hidden` class and owning the same `role`/`aria`/
 * roving-tabindex contract. To follow the APG tabs pattern the panels still
 * come directly after the strip, with nothing between them; triggers and
 * content that live apart are disclosures, not tabs:
 *
 *     <craft-tabs label="Entry settings">
 *       <craft-tab slot="tab" controls="form-tab-1">Content</craft-tab>
 *       <craft-tab slot="tab" controls="form-tab-2">Settings</craft-tab>
 *     </craft-tabs>
 *     <section id="form-tab-1">…</section>
 *     <section id="form-tab-2" class="hidden">…</section>
 *
 * The mode is chosen from that explicit signal, not inferred from a missing
 * panel count, and it is fixed at first render — a strip is all-`controls` or
 * all-slotted, never a mix. Keyboard navigation, `selectedIndex` and
 * `craft-tab-show` behave identically either way.
 *
 * Replacing the external panels' markup (re-rendering the fragment they live
 * in) leaves the new elements unwired — call {@link CraftTabs.refresh} after.
 *
 * ## Overflow
 *
 * A horizontal strip too narrow for its tabs collapses the ones that don't fit
 * into a `<craft-action-menu>` at the end, rather than scrolling or wrapping.
 * Tabs collapse from the end in document order, and the selected tab is always
 * kept in the strip — picking a tab from the menu swaps it back into view. A
 * selected tab that's too wide for the strip on its own truncates its label.
 *
 * Collapsed tabs get the `hidden` attribute, so they leave the accessibility
 * tree along with the layout and are reachable only through the menu. Strips
 * placed on the inline axis run down the block axis and are left alone.
 *
 * ## Equal-width tabs
 *
 * With `equal-width`, the tabs divide the strip between them instead of each
 * holding the width of its own label — four tabs take a quarter each, however
 * long their labels are:
 *
 *     <craft-tabs label="Entry settings" equal-width>
 *       <craft-tab slot="tab">Content</craft-tab>
 *       <div slot="panel">…</div>
 *       <craft-tab slot="tab">Advanced settings</craft-tab>
 *       <div slot="panel">…</div>
 *     </craft-tabs>
 *
 * This replaces the overflow behavior rather than combining with it: tabs that
 * share the width always fit, so nothing collapses into the menu, and a label
 * with no room left shrinks (wrapping, then clipping) in place. Inline
 * placements are unaffected — their tabs already span the strip.
 *

 * @slot tab - The tab triggers, one per panel. Normally `<craft-tab>`.
 * @slot panel - The panels, one per tab, in the same order. Omitted entirely
 *   in external-panel mode.
 *
 * @event craft-before-tab-show - Fired before a click, arrow key, or overflow
 *   menu pick selects another tab, with the tab's index in `detail.index`.
 *   Cancelable: preventing it leaves the selection where it was, so a page can
 *   ask before showing a tab, then set `selectedIndex` itself. Note it does not
 *   bubble, so listen on the element itself.
 * @event craft-tab-show - Fired when the selected tab changes, by click or
 *   keyboard. Read `selectedIndex` off the target for the new index. Note it
 *   does not bubble, so listen on the element itself.
 *
 * @csspart base - The wrapper around both regions, which owns the placement.
 * @csspart strip - The tab row: the tablist plus the overflow menu, and what
 *   carries the rule along the strip.
 * @csspart tab-group - The `role="tablist"` element holding the tabs. Kept
 *   separate from the strip so the overflow menu isn't a child of the tablist.
 * @csspart overflow-menu - The `<craft-action-menu>` holding the collapsed
 *   tabs. Present but `hidden` while everything fits.
 * @csspart panels - The container holding the panels.
 *
 * @attr label - The tablist's accessible name. Required: a strip rendered
 *   without one logs an error.
 *
 * @attr size - The scale of the strip: `small`, `medium` (the default), or
 *   `large`. Sets the strip's font size, which the tabs and the overflow
 *   invoker size themselves from.
 *
 * @attr equal-width - Give every tab the same share of the strip's width
 *   rather than the width of its own label. Turns off overflow collapsing, and
 *   does nothing on the inline placements.
 *
 * @cssproperty --c-tabs-gap - Space between the tab strip and the panels.
 *   Defaults to `--c-spacing-lg`. Unused when the tabs control panels
 *   elsewhere, which whatever holds them spaces instead.
 * @cssproperty --c-tabs-tab-gap - Space between adjacent tabs. Defaults to
 *   `--c-spacing-sm`, or `--c-spacing-md` on the inline placements.
 * @cssproperty --c-tabs-strip-min-inline-size - Minimum width of the tab
 *   strip on the inline placements. Defaults to `120rem / 16`.
 * @cssproperty --c-tabs-border - Color of the rule along the tab strip.
 *   Defaults to `--c-color-neutral-border-quiet`.
 * @cssproperty --c-tabs-font-size - Font size of the tab strip, and so the
 *   scale of everything in it. Set by `size`; override for a scale between the
 *   named ones.
 */
export default class CraftTabs extends LitElement {
  static override styles = [hostStyles, styles];

  #selectedIndex = 0;

  /**
   * The index of the selected tab. Slotted tabs and panels update as soon as
   * it's set; external panels update with the next render.
   */
  @property({type: Number, attribute: 'selected-index', reflect: true})
  get selectedIndex(): number {
    return this.#selectedIndex;
  }

  set selectedIndex(value: number) {
    this.#selectedIndex = value;

    // External panels are often also rendered by a framework, whose pending
    // re-render would overwrite a synchronous change.
    if (!this.#external) {
      this.#apply();
    }
  }

  /**
   * Where the strip sits relative to the panels: `block-start` (the default)
   * puts it above them, `block-end` below, `inline-start` before them (left in
   * LTR, right in RTL) and `inline-end` after.
   *
   * Everything follows from this: the flex direction, which edge carries the
   * rule, where each tab's selected indicator sits, the `aria-orientation`
   * hint, and whether the strip collapses its overflow (only the block
   * placements do — see the overflow notes above). The CSS is written in
   * logical properties throughout, so the inline placements swap sides in RTL
   * on their own.
   */
  @property({reflect: true}) placement: TabsPlacementValue =
    TabsPlacement.BlockStart;
  /**
   * How the strip is drawn: `line` (the default) rules it off from the panels
   * and underlines the selected tab; `fill` sets the tabs on a quiet track and
   * raises the selected one, for a strip that sits among other controls, such
   * as an edition picker in a purchase panel. `fill` is drawn for the block
   * placements.
   */
  @property({reflect: true}) appearance: TabsAppearanceValue =
    TabsAppearance.Line;

  /**
   * The accessible name of the tablist, describing what the tabs switch
   * between (e.g. "Details"). The tablist lives in the shadow root, where an
   * `aria-labelledby` on the host can't reach it, so the name is passed in as
   * text and applied there.
   *
   * Required. An attribute can't be enforced, so a strip that renders without
   * one reports it on the console rather than failing.
   */
  @property() label: string | null = null;

  /**
   * Whether every tab takes an equal share of the strip's width, rather than
   * each holding the width of its own label.
   *
   * Turns off the overflow collapsing described above, which measures natural
   * widths to decide what fits — widths this makes a function of the container
   * instead of the label, leaving nothing to measure. Equal-width tabs share
   * the space they're given, so there is never anything to collapse.
   *
   * Only the block placements divide a width; an inline strip runs down the
   * block axis, where its tabs already span it, so this does nothing there.
   */
  @property({type: Boolean, reflect: true, attribute: 'equal-width'})
  equalWidth = false;

  /**
   * Whether the selected tab is mirrored in `location.hash`, on by default.
   *
   * Only a tab naming a panel through `controls` has a hash: that id is the
   * page's, so it means something in a URL and survives a reload. A slotted
   * strip's ids are generated per render, so there is nothing to link to and
   * nothing is written.
   *
   * Set `sync-location-hash="false"` where the strip isn't the page's own — a
   * dialog, or a slideout over a page whose URL belongs to what's behind it.
   */
  @property({
    attribute: 'sync-location-hash',
    converter: {fromAttribute: (value: string | null) => value !== 'false'},
  })
  syncLocationHash = true;

  /**
   * Which axis the tab strip runs along: `horizontal` or `vertical`.
   *
   * @deprecated Use {@link CraftTabs.placement}, which says which *side* the
   *   strip is on as well as which axis. This is an alias over it —
   *   `horizontal` maps to `block-start` and `vertical` to `inline-start`, and
   *   reading it back reports the axis of whatever placement is set.
   */
  @property({reflect: true})
  get layout(): TabsLayoutValue {
    return this.#inline ? TabsLayout.Vertical : TabsLayout.Horizontal;
  }

  set layout(value: TabsLayoutValue) {
    this.placement =
      value === TabsLayout.Vertical
        ? TabsPlacement.InlineStart
        : TabsPlacement.BlockStart;
  }

  /** Whether the strip runs down the block axis, beside the panels. */
  get #inline(): boolean {
    return INLINE_PLACEMENTS.includes(this.placement);
  }

  get #navigationKeys(): Set<string> {
    return NAVIGATION_KEYS[this.#inline ? 'vertical' : 'horizontal'];
  }

  /**
   * How large the strip is. Expressed as a font size on the strip and nothing
   * else: `<craft-tab>`'s padding is `em`-based and the overflow invoker's
   * icon scales with its own text, so both follow from ordinary inheritance
   * rather than a second set of per-size rules. See tabs.styles.ts.
   */
  @property({reflect: true}) size: SizeValue = 'medium';

  /** Cleanup for the listeners bound to each tab. */
  #tabCleanup: Array<() => void> = [];

  /** Whether this strip drives panels elsewhere in the document. */
  #external = false;

  /** Indexes of the tabs currently collapsed into the overflow menu. */
  #overflowed: number[] = [];

  /** What the overflow menu's actions were last built from. */
  #overflowSignature: string | null = null;

  /**
   * The selection the last `craft-tab-show` reported, so moving an invalid
   * selection onto a real tab isn't announced as a change.
   */
  #announcedIndex: number | null = null;

  #resizeObserver?: ResizeObserver;

  #measureQueued = false;

  /** The slotted tab triggers, in document order. */
  get tabs(): HTMLElement[] {
    return this.#slotted('tab');
  }

  /** The slotted panels, in document order. Empty in external-panel mode. */
  get panels(): HTMLElement[] {
    return this.#slotted('panel');
  }

  #slotted(slot: string): HTMLElement[] {
    return Array.from(this.children).filter(
      (child): child is HTMLElement =>
        child instanceof HTMLElement && child.slot === slot
    );
  }

  /** The tabs, narrowed — normally `<craft-tab>`s. */
  get #tabs(): CraftTab[] {
    return this.tabs as CraftTab[];
  }

  get #tabGroup(): HTMLElement | null {
    return this.shadowRoot?.querySelector('.tabs__tab-group') ?? null;
  }

  get #overflowMenu(): CraftActionMenu | null {
    return this.shadowRoot?.querySelector('.tabs__overflow') ?? null;
  }

  /**
   * Re-resolves the external panels and reapplies their wiring. Needed after
   * the markup holding them is replaced (an Inertia fragment re-render, say):
   * the ids come back identical but the elements are new, so the `role`,
   * `aria-labelledby`, and visibility this strip put on them are gone.
   *
   * Also re-measures the overflow.
   */
  refresh() {
    this.#apply();
    this.#measureOverflow();
  }

  override firstUpdated(changedProperties: PropertyValues) {
    super.firstUpdated(changedProperties);

    // Decided from an explicit author signal rather than an absent panel
    // count, so a strip that simply hasn't been filled in yet doesn't quietly
    // land in the wrong mode.
    this.#external = this.#tabs.some((tab) => tab.controls);
    this.shadowRoot
      ?.querySelector('.tabs')
      ?.classList.toggle('tabs--external', this.#external);

    const tabSlot = this.shadowRoot?.querySelector('slot[name="tab"]');
    tabSlot?.addEventListener('slotchange', this.#setup);
    // A panel can be added or replaced while its tab stays put, and the new
    // one needs its pairing and visibility too.
    this.shadowRoot
      ?.querySelector('slot[name="panel"]')
      ?.addEventListener('slotchange', this.#setup);
    this.#setup();

    this.#announcedIndex = this.selectedIndex;

    if (this.syncLocationHash) {
      this.#selectFromHash();
    }

    // Overflow is independent of the mode: the strip is the same either way.
    tabSlot?.addEventListener('slotchange', this.#queueMeasure);
    this.#connectListeners();
    this.#measureOverflow();

    if (!this.label) {
      console.error(
        '<craft-tabs> needs a `label` naming what its tabs switch between.',
        this
      );
    }
  }

  override connectedCallback() {
    super.connectedCallback();

    // A strip moved in the DOM is disconnected and reconnected without
    // another first render, so what the disconnect tore down is rebuilt here.
    if (this.hasUpdated) {
      this.#setup();
      this.#connectListeners();
    }
  }

  /** The listeners and observer `disconnectedCallback` tears down. */
  #connectListeners() {
    if (this.syncLocationHash) {
      window.addEventListener('hashchange', this.#selectFromHash);
    }

    this.#resizeObserver = new ResizeObserver(this.#queueMeasure);
    this.#resizeObserver.observe(this);
  }

  override disconnectedCallback() {
    super.disconnectedCallback();
    window.removeEventListener('hashchange', this.#selectFromHash);
    this.#teardown();
    this.#resizeObserver?.disconnect();
    this.#resizeObserver = undefined;
  }

  protected override updated(changedProperties: PropertyValues) {
    super.updated(changedProperties);

    // The move requests another update, which does the rest.
    if (changedProperties.has('selectedIndex') && this.#normalizeSelection()) {
      return;
    }

    if (changedProperties.has('selectedIndex')) {
      if (this.#external) {
        this.#apply();
      }

      // The initial render, and a selection moved off nothing, are left
      // quiet: neither is a change anyone made.
      if (
        this.#announcedIndex !== null &&
        this.selectedIndex !== this.#announcedIndex
      ) {
        this.#writeHash();
        this.dispatchEvent(new CustomEvent('craft-tab-show'));
      }

      this.#announcedIndex = this.selectedIndex;
    }

    if (
      changedProperties.has('selectedIndex') ||
      changedProperties.has('placement') ||
      changedProperties.has('size') ||
      changedProperties.has('equalWidth')
    ) {
      // The selected tab is never left in the menu, so a selection landing on
      // a collapsed tab has to redraw the strip. A size change resizes the tabs
      // without resizing the host, so the ResizeObserver never sees it. Turning
      // `equalWidth` off restores the natural widths the menu is measured
      // from, and so has to redraw the strip that was left un-collapsed.
      this.#measureOverflow();
    }
  }

  /**
   * Moves a selection that points at no usable tab — `-1`, an index past the
   * end, a disabled tab, a slotted tab without a panel, or a tab that has since
   * been removed — onto the first usable one: a tab strip always has a tab
   * selected. Returns whether it moved, which requests another update.
   */
  #normalizeSelection(): boolean {
    if (this.#usable(this.selectedIndex)) {
      return false;
    }

    const first = this.#tabs.findIndex((_, index) => this.#usable(index));

    if (first < 0 || first === this.selectedIndex) {
      return false;
    }

    this.selectedIndex = first;

    return true;
  }

  /**
   * Whether a tab can be selected: it exists, isn't disabled, and has a panel.
   * A slotted tab past the last panel is left inert. An external tab's panel
   * may not have been rendered yet, so it isn't required.
   */
  #usable(index: number): boolean {
    const tab = this.#tabs[index];

    return (
      !!tab && !tab.disabled && (this.#external || index < this.panels.length)
    );
  }

  /** Exactly one tab is in the tab order: the selected one. */
  #syncTabindex() {
    this.#tabs.forEach((tab, index) => {
      tab.setAttribute('tabindex', index === this.selectedIndex ? '0' : '-1');
    });
  }

  /** The hash a tab is reached by: the id of the panel it names. */
  #hashFor(index: number): string | null {
    return this.#tabs[index]?.controls || null;
  }

  /** Selects the tab the current hash names, if it names one. */
  #selectFromHash = () => {
    const hash = decodeURIComponent(window.location.hash.slice(1));

    if (hash === '') {
      return;
    }

    const index = this.#tabs.findIndex(
      (_, position) => this.#hashFor(position) === hash
    );

    if (index >= 0 && index !== this.selectedIndex) {
      this.selectedIndex = index;
    }
  };

  /**
   * Mirrors the selection into the hash.
   *
   * Replaces rather than pushes: moving between tabs isn't navigation, and a
   * history entry per tab would make Back walk them instead of leaving the
   * page.
   */
  #writeHash(): void {
    const hash = this.syncLocationHash
      ? this.#hashFor(this.selectedIndex)
      : null;

    if (hash === null) {
      return;
    }

    const url = new URL(window.location.href);
    url.hash = hash;
    window.history.replaceState(window.history.state, '', url);
  }

  /**
   * Binds the interaction listeners to each tab, then wires the panels. Re-run
   * on every slot change, so it tears down first rather than stacking
   * listeners on the tabs that survived.
   */
  #setup = () => {
    this.#teardown();

    if (!this.#external && this.tabs.length !== this.panels.length) {
      console.warn(
        `The amount of tabs (${this.tabs.length}) doesn't match the amount of panels (${this.panels.length}).`
      );
    }

    this.#tabs.forEach((tab, index) => {
      const onClick = () => this.#select(index, true);
      const onKeydown = (event: KeyboardEvent) => {
        // Claim the keys we navigate with before they scroll the page.
        if (this.#navigationKeys.has(event.key)) {
          event.preventDefault();
        }
      };
      const onKeyup = (event: KeyboardEvent) => this.#handleKeyup(event);

      tab.addEventListener('click', onClick);
      tab.addEventListener('keydown', onKeydown);
      tab.addEventListener('keyup', onKeyup);

      this.#tabCleanup.push(() => {
        tab.removeEventListener('click', onClick);
        tab.removeEventListener('keydown', onKeydown);
        tab.removeEventListener('keyup', onKeyup);
      });
    });

    // A slot change can remove the selected tab, or the first can be disabled.
    if (!this.#normalizeSelection()) {
      this.#apply();
    }
  };

  #teardown() {
    while (this.#tabCleanup.length) {
      this.#tabCleanup.pop()?.();
    }
  }

  /**
   * Puts the full tab/tabpanel contract on both halves: the accessibility
   * wiring, the roving tabindex, and the panels' visibility. Idempotent, and
   * re-run rather than diffed — external panels can be replaced wholesale
   * underneath us.
   */
  #apply() {
    if (!this.hasUpdated) {
      return;
    }

    const slotted = this.panels;
    const panels = this.#tabs.map((tab, index) =>
      this.#external ? this.#panelFor(tab) : (slotted[index] ?? null)
    );

    // A strip whose panels are all missing is the normal state of a page whose
    // panel markup is still being injected, so it stays quiet. Some resolving
    // and some not is an author error worth reporting.
    const reportMissing = panels.some(Boolean);

    this.#tabs.forEach((tab, index) => {
      const selected = index === this.selectedIndex;
      const panel = panels[index];

      tab.id ||= uniqueId('tab');
      tab.setAttribute('role', 'tab');
      tab.toggleAttribute('selected', selected);
      tab.setAttribute('aria-selected', String(selected));

      if (!panel) {
        if (this.#external && reportMissing) {
          console.error(
            `<craft-tabs> found no panel with id "${tab.controls}".`,
            tab
          );
        }
        return;
      }

      panel.id ||= uniqueId('panel');
      tab.setAttribute('aria-controls', panel.id);
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', tab.id);

      // Panels whose content doesn't start with something focusable need to be
      // reachable themselves (WAI-ARIA APG tabs pattern).
      if (!panel.hasAttribute('tabindex')) {
        panel.setAttribute('tabindex', '0');
      }

      // External panels use Craft's `hidden` class, which is how the server
      // renders them collapsed in the first place. Slotted ones are hidden by
      // the stylesheet, from `selected`.
      if (this.#external) {
        panel.classList.toggle('hidden', !selected);
      }

      panel.toggleAttribute('selected', selected);
    });

    if (!this.#external) {
      slotted
        .slice(this.#tabs.length)
        .forEach((panel) => panel.removeAttribute('selected'));
    }

    this.#syncTabindex();
  }

  #panelFor(tab: CraftTab): HTMLElement | null {
    return tab.controls ? document.getElementById(tab.controls) : null;
  }

  /*
  |--------------------------------------------------------------------------
  | Overflow
  |--------------------------------------------------------------------------
  */

  #queueMeasure = () => {
    if (this.#measureQueued) {
      return;
    }

    // Coalesce the burst of callbacks a resize produces, and get off the
    // ResizeObserver callback before writing layout back.
    this.#measureQueued = true;
    requestAnimationFrame(() => {
      this.#measureQueued = false;
      this.#measureOverflow();
    });
  };

  /**
   * Decides which tabs fit and collapses the rest into the menu.
   *
   * Reads layout directly rather than going through a render: this runs from a
   * `ResizeObserver`, and a measurement that waited on Lit's update queue would
   * show the user a frame of the wrong strip.
   */
  #measureOverflow() {
    const group = this.#tabGroup;
    const menu = this.#overflowMenu;
    const tabs = this.#tabs;

    if (!group || !menu) {
      return;
    }

    // A strip placed on the inline axis runs down the block axis, which the
    // inline measurement below doesn't describe, so it never collapses.
    //
    // Equal-width tabs are left alone for a different reason: they stretch to
    // fill the strip, so `offsetWidth` reports the share each was given rather
    // than the width its label wants, and the comparison below would be
    // measuring the container against itself.
    if (this.#inline || this.equalWidth || tabs.length === 0) {
      this.#applyOverflow([]);
      return;
    }

    // Measure from a clean slate — every tab laid out at its natural width, the
    // menu taking no room — so a tab that has since been given space comes back.
    tabs.forEach((tab) => tab.removeAttribute('hidden'));
    menu.hidden = true;
    group.classList.add('tabs__tab-group--measuring');

    const gap = this.#tabGap(group);
    const widths = tabs.map((tab) => tab.offsetWidth);
    group.classList.remove('tabs__tab-group--measuring');
    const natural = widths.reduce(
      (total, width, index) => total + width + (index ? gap : 0),
      0
    );

    if (natural <= group.clientWidth + FIT_TOLERANCE) {
      this.#applyOverflow([]);
      return;
    }

    // Showing the menu narrows the tablist, so the budget has to be read back
    // with it in place rather than estimated.
    menu.hidden = false;
    const available = group.clientWidth;

    const visible: number[] = [];
    let used = 0;

    for (let index = 0; index < tabs.length; index++) {
      const width = widths[index]! + (visible.length ? gap : 0);

      // Collapse from the first tab that doesn't fit onward: a later, narrower
      // tab jumping the queue would reorder the strip.
      if (used + width > available + FIT_TOLERANCE) {
        break;
      }

      used += width;
      visible.push(index);
    }

    // The selected tab always stays in the strip, so evict from the end until
    // it has room. `visible` is contiguous from 0, so popping walks backwards.
    const selected = this.selectedIndex;

    if (
      selected >= 0 &&
      selected < tabs.length &&
      !visible.includes(selected)
    ) {
      const selectedWidth = widths[selected]!;

      while (visible.length && used + selectedWidth + gap > available) {
        const evicted = visible.pop()!;
        used -= widths[evicted]! + (visible.length ? gap : 0);
      }

      visible.push(selected);
    }

    const kept = new Set(visible);
    this.#applyOverflow(
      tabs.map((_, index) => index).filter((index) => !kept.has(index))
    );
  }

  /** The gap between tabs, as laid out. */
  #tabGap(group: HTMLElement): number {
    const gap = parseFloat(getComputedStyle(group).columnGap);

    return Number.isFinite(gap) ? gap : 0;
  }

  #applyOverflow(overflowed: number[]) {
    const menu = this.#overflowMenu;
    const collapsed = new Set(overflowed);

    this.#tabs.forEach((tab, index) => {
      tab.toggleAttribute('hidden', collapsed.has(index));
    });

    this.#overflowed = overflowed;

    if (!menu) {
      return;
    }

    menu.hidden = overflowed.length === 0;

    // New actions rebuild the menu's items, which drops focus out of an open
    // menu, so a measurement that collapsed the same tabs leaves them alone.
    const signature = JSON.stringify(
      overflowed.map((index) => {
        const tab = this.#tabs[index]!;

        return [index, tab.textContent?.trim() ?? '', tab.disabled];
      })
    );

    if (signature !== this.#overflowSignature) {
      this.#overflowSignature = signature;
      menu.actions = this.#overflowActions();
    }
  }

  #overflowActions(): ActionMenuItem[] {
    return this.#overflowed.map((index) => {
      const tab = this.#tabs[index]!;

      return {
        label: tab.textContent?.trim() ?? '',
        disabled: tab.disabled,
        onClick: () => this.#selectFromMenu(index),
      };
    });
  }

  /**
   * Selecting a collapsed tab. The measurement that follows pulls it back into
   * the strip, which has to happen before the focus lands — a `hidden` element
   * can't take it.
   */
  #selectFromMenu(index: number) {
    const tab = this.#tabs[index];

    if (!tab || !this.#usable(index)) {
      return;
    }

    // craft-action-menu closes itself when an item is clicked, but only for
    // items it can still find assigned to its content slot — which isn't the
    // case once its overlay has moved that content elsewhere. Close it here
    // rather than leave the menu hanging open over the strip.
    const menu = this.#overflowMenu;

    if (menu) {
      menu.open = false;
    }

    if (!this.#mayShow(index)) {
      return;
    }

    this.selectedIndex = index;
    this.#measureOverflow();
    tab.focus();
  }

  /**
   * The overflow menu is part of the strip, so its own events stay inside it:
   * leaving the shadow root, they'd read as the strip's.
   */
  #stopOverflowMenuEvent = (event: Event) => {
    if (event.target === event.currentTarget) {
      event.stopPropagation();
    }
  };

  /** Whether nothing cancels showing another tab. See `craft-before-tab-show`. */
  #mayShow(index: number): boolean {
    return (
      index === this.selectedIndex ||
      this.dispatchEvent(
        new CustomEvent('craft-before-tab-show', {
          cancelable: true,
          detail: {index},
        })
      )
    );
  }

  #select(index: number, withFocus: boolean) {
    const tab = this.#tabs[index];

    if (!tab || !this.#usable(index) || !this.#mayShow(index)) {
      return;
    }

    this.selectedIndex = index;

    if (withFocus) {
      tab.focus();
    }
  }

  #handleKeyup(event: KeyboardEvent) {
    if (!this.#navigationKeys.has(event.key)) {
      return;
    }

    const next = this.#nextIndex(event.key);

    if (next !== -1) {
      this.#select(next, true);
    }
  }

  /**
   * The next selectable tab for a navigation key. Skips disabled tabs, and
   * collapsed ones — those are out of the strip entirely, so arrowing into one
   * would move focus to something the user can't see.
   */
  #nextIndex(key: string): number {
    const tabs = this.#tabs;
    const selectable = (index: number) =>
      this.#usable(index) && !tabs[index]!.hidden;

    if (key === 'Home') {
      return tabs.findIndex((_, index) => selectable(index));
    }

    if (key === 'End') {
      for (let index = tabs.length - 1; index >= 0; index--) {
        if (selectable(index)) {
          return index;
        }
      }

      return -1;
    }

    const step = key === 'ArrowRight' || key === 'ArrowDown' ? 1 : -1;

    // Walk at most a full lap so a strip of entirely disabled tabs terminates.
    for (let hop = 1; hop <= tabs.length; hop++) {
      const offset = (this.selectedIndex + step * hop) % tabs.length;
      const index = (offset + tabs.length) % tabs.length;

      if (selectable(index)) {
        return index;
      }
    }

    return -1;
  }

  override render() {
    return html`
      <div class="tabs" part="base">
        <div class="tabs__strip" part="strip">
          <div
            class="tabs__tab-group"
            part="tab-group"
            role="tablist"
            aria-label="${this.label || nothing}"
            aria-orientation="${this.#inline ? 'vertical' : 'horizontal'}"
          >
            <slot name="tab"></slot>
          </div>
          <!--
            The menu sits beside the tablist rather than inside it, so the
            tablist holds nothing but tabs. Its \`hidden\` state and \`actions\`
            are driven imperatively from the overflow measurement, not bound
            here — the measurement runs between renders and would otherwise
            fight Lit over the same attribute.
          -->
          <craft-action-menu
            class="tabs__overflow"
            part="overflow-menu"
            placement="bottom-end"
            hidden
            @craft-show=${this.#stopOverflowMenuEvent}
            @craft-hide=${this.#stopOverflowMenuEvent}
            @craft-after-show=${this.#stopOverflowMenuEvent}
            @craft-after-hide=${this.#stopOverflowMenuEvent}
            @craft-select=${this.#stopOverflowMenuEvent}
          >
            <!--
              Slotted rather than left to the menu's generated default, which
              asks craft-button for a \`variant="inherit"\` that isn't one of its
              variants — so it falls back to the solid fill and lands a filled
              button in the middle of the tab strip.
            -->
            <craft-button
              slot="invoker"
              part="overflow-invoker"
              type="button"
              variant="plain"
              size="small"
              flush="inline-end"
            >
              <!--
                The name has to come from the icon: craft-button does not
                name itself, so an icon-only button with nothing else to read
                is nameless. A label on the icon (or aria-label on the host)
                is what supplies one.
              -->
              <craft-icon
                name="ellipsis"
                label="${t('More tabs')}"
              ></craft-icon>
            </craft-button>
          </craft-action-menu>
        </div>
        <div class="tabs__panels" part="panels">
          <slot name="panel"></slot>
        </div>
      </div>
    `;
  }
}

// Moving an unusable selection onto a real tab is an update from an update.
CraftTabs.disableWarning?.('change-in-update');

if (!customElements.get('craft-tabs')) {
  customElements.define('craft-tabs', CraftTabs);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-tabs': CraftTabs;
  }
}
