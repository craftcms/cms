import {
  computed,
  inject,
  readonly,
  shallowReactive,
  shallowRef,
  type ComputedRef,
  type InjectionKey,
  type ShallowRef,
} from 'vue';
import type {DetailsPanel} from '@/common/components/detailsPanels';

/** What takes focus as a panel opens, in place of what the panel would focus itself. */
export type PanelFocusTarget = () => HTMLElement | null | undefined;

/**
 * Opens and closes panels for the screen's details column, which carries it
 * out once it's mounted.
 */
export interface ScreenPanelsController {
  open(panelId: string, withFocus: boolean, focus?: PanelFocusTarget): void;
  close(panelId: string, returnFocus: boolean): void;
}

/**
 * The panels in a screen's details column, and which one is open. Each screen
 * has its own: a page's, and one for each slideout. Pages add theirs with
 * `ScreenPanel` while they're mounted; the shell can add panels that stay
 * from page to page.
 */
export interface ScreenPanels {
  /** The panels, in rail order. */
  readonly panels: ComputedRef<readonly DetailsPanel[]>;
  /** The panels with a button in the rail, in rail order. */
  readonly railPanels: ComputedRef<readonly DetailsPanel[]>;
  /** The open panel, or `null` when the column is folded to its rail. */
  readonly openPanelId: Readonly<ShallowRef<string | null>>;
  /** The open panel while the column slides shut, which counts as closed. */
  readonly closingPanelId: Readonly<ShallowRef<string | null>>;
  /**
   * The panel the shell folded the column on for lack of room, which comes
   * back once there's room again, or `null`.
   */
  readonly panelClosedByShell: Readonly<ShallowRef<string | null>>;
  /**
   * Counts the times a page’s panels have arrived after there were none,
   * which is when a new page’s panels are shown, so the column opens on
   * them as it would on a fresh page.
   */
  readonly pageGeneration: Readonly<ShallowRef<number>>;
  /** Where each panel goes, by panel id. */
  readonly sections: ReadonlyMap<string, HTMLElement>;
  /** Adds a panel, or updates the one with its id. */
  register(panel: DetailsPanel): void;
  unregister(panelId: string): void;
  /**
   * Opens a panel once it’s in the column. Focus moves into it, unless the
   * caller keeps it where it is, such as when a panel is restored on load.
   * `focus` names something in the panel to focus instead of its heading,
   * such as a field the caller sent the person there to fill in. When it
   * finds nothing, the panel's own focus applies.
   */
  open(
    panelId: string,
    options?: {withFocus?: boolean; focus?: PanelFocusTarget}
  ): void;
  /**
   * Folds the column, if the panel is the open one. Focus goes to the panel’s
   * trigger, unless the caller keeps it, such as a button that toggles it.
   */
  close(panelId: string, options?: {returnFocus?: boolean}): void;
  /** Set by the details column while it's mounted. */
  attach(controller: ScreenPanelsController | null): void;

  // The details column's side: it renders the panels and carries out the
  // policy below, which decides which one is open.

  /** Records that the open panel is closing, or no longer is. */
  setClosing(panelId: string | null): void;
  /** Records, or forgets, the element a panel goes in. */
  setSection(panelId: string, element: HTMLElement | null): void;
  /**
   * Opens the column as it would on a fresh page. `preferred` is the panel the
   * column would rather open on — a remembered one or the URL hash's — `null`
   * to stay folded, or `undefined` for the default.
   */
  start(preferred: PreferredPanel): void;
  /** Opens the column on a new page's panels, folded if it's overlaid. */
  startPage(preferred: PreferredPanel, overlaid: boolean): void;
  /**
   * Follows the panels as they come and go: an open panel that goes away
   * falls back to the page's first, and until one is opened on purpose the
   * column follows the page's first as panels arrive in turn.
   */
  reconcile(preferred: PreferredPanel): void;
  /** Opens a panel on purpose: by the person, the URL hash, or a request. */
  select(panelId: string): void;
  /** Folds the column, if the panel is the open one. Returns whether it was. */
  deselect(panelId: string): boolean;
  /**
   * Folds the column once the shell overlays it, or brings back the panel
   * that closed once there's room again. One the person closed stays closed.
   */
  setOverlaid(overlaid: boolean): void;
}

/** See {@link ScreenPanels.start}. */
export type PreferredPanel = string | null | undefined;

export function createScreenPanels(): ScreenPanels {
  const registered = shallowReactive(new Map<string, DetailsPanel>());
  const openPanelId = shallowRef<string | null>(null);
  const closingPanelId = shallowRef<string | null>(null);
  const pageGeneration = shallowRef(0);
  const sections = shallowReactive(new Map<string, HTMLElement>());
  let controller: ScreenPanelsController | null = null;
  /** A panel to open once the column is mounted and lists it. */
  let pendingOpen: {
    panelId: string;
    withFocus: boolean;
    focus?: PanelFocusTarget;
  } | null = null;
  /**
   * Whether the open panel was opened on purpose: by the person, the URL
   * hash, or a request, rather than by default.
   */
  let openedOnPurpose = false;
  /** The panel the shell closed for lack of room, to bring back with it. */
  const panelClosedByShell = shallowRef<string | null>(null);

  const panels = computed(() =>
    [...registered.values()].sort(
      (first, second) => (first.order ?? 0) - (second.order ?? 0)
    )
  );

  const railPanels = computed(() =>
    panels.value.filter((panel) => !panel.withoutTrigger)
  );

  function isVisible(panelId: string | null): boolean {
    return panels.value.some((panel) => panel.id === panelId);
  }

  /**
   * The panel a column opens on: the page's first that isn't closed by default,
   * so a panel that stays from page to page doesn't take over the page's
   * details, or that one when the page has none. A page whose panels are all
   * closed by default keeps the column folded. A panel without a trigger is
   * only opened by its page.
   */
  function defaultPanelId(): string | null {
    const pagePanels = railPanels.value.filter((panel) => !panel.persistent);

    if (pagePanels.length) {
      return pagePanels.find((panel) => !panel.closedByDefault)?.id ?? null;
    }

    return railPanels.value[0]?.id ?? null;
  }

  /** The panel to open on when a page's panels arrive. */
  function initialPanelId(preferred: PreferredPanel): string | null {
    // One that stays from page to page, opened on purpose, stays open.
    if (
      openedOnPurpose &&
      panels.value.find((panel) => panel.id === openPanelId.value)?.persistent
    ) {
      return openPanelId.value;
    }

    openedOnPurpose = false;

    if (preferred === null) {
      return null;
    }

    return preferred !== undefined && isVisible(preferred)
      ? preferred
      : defaultPanelId();
  }

  function hasPagePanels(): boolean {
    return [...registered.values()].some((panel) => !panel.persistent);
  }

  function flushPendingOpen(): void {
    if (controller && pendingOpen && registered.has(pendingOpen.panelId)) {
      const {panelId, withFocus, focus} = pendingOpen;
      pendingOpen = null;
      controller.open(panelId, withFocus, focus);
    }
  }

  return {
    panels,
    railPanels,
    openPanelId: readonly(openPanelId),
    closingPanelId: readonly(closingPanelId),
    panelClosedByShell: readonly(panelClosedByShell),
    pageGeneration,
    sections,

    register(panel) {
      if (!panel.persistent && !registered.has(panel.id) && !hasPagePanels()) {
        pageGeneration.value++;
      }

      registered.set(panel.id, panel);
      flushPendingOpen();
    },

    unregister(panelId) {
      // A panel that stays from page to page only goes when it leaves the
      // screen, such as for another one, so neither the shell nor the panel
      // the column would rather open on, such as the URL hash's, brings it
      // back: the column keeps to the panel it falls back to, as it would
      // had the person opened this one. Others come back with the next
      // page's panels.
      if (registered.get(panelId)?.persistent) {
        if (panelClosedByShell.value === panelId) {
          panelClosedByShell.value = null;
        }

        if (openPanelId.value === panelId) {
          openedOnPurpose = true;
        }
      }

      registered.delete(panelId);
    },

    open(
      panelId,
      {
        withFocus = true,
        focus,
      }: {withFocus?: boolean; focus?: PanelFocusTarget} = {}
    ) {
      pendingOpen = {panelId, withFocus, focus};
      flushPendingOpen();
    },

    close(panelId, {returnFocus = true} = {}) {
      if (pendingOpen?.panelId === panelId) {
        pendingOpen = null;
      }

      controller?.close(panelId, returnFocus);
    },

    attach(next) {
      controller = next;
      flushPendingOpen();
    },

    setClosing(panelId) {
      closingPanelId.value = panelId;
    },

    setSection(panelId, element) {
      if (element) {
        sections.set(panelId, element);
      } else if (sections.get(panelId)) {
        sections.delete(panelId);
      }
    },

    start(preferred) {
      openedOnPurpose = false;
      panelClosedByShell.value = null;
      openPanelId.value = initialPanelId(preferred);
    },

    startPage(preferred, overlaid) {
      openPanelId.value = overlaid ? null : initialPanelId(preferred);
    },

    reconcile(preferred) {
      if (openPanelId.value && !isVisible(openPanelId.value)) {
        openPanelId.value = panels.value.some((panel) => !panel.persistent)
          ? defaultPanelId()
          : null;
      } else if (openPanelId.value !== null && !openedOnPurpose) {
        openPanelId.value = initialPanelId(preferred);
      }
    },

    select(panelId) {
      openPanelId.value = panelId;
      openedOnPurpose = true;
      panelClosedByShell.value = null;
    },

    deselect(panelId) {
      if (openPanelId.value !== panelId) {
        return false;
      }

      openPanelId.value = null;
      panelClosedByShell.value = null;

      return true;
    },

    setOverlaid(overlaid) {
      if (overlaid) {
        if (openPanelId.value !== null) {
          panelClosedByShell.value = openPanelId.value;
          openPanelId.value = null;
        }

        return;
      }

      if (panelClosedByShell.value !== null && openPanelId.value === null) {
        openPanelId.value = isVisible(panelClosedByShell.value)
          ? panelClosedByShell.value
          : defaultPanelId();
      }

      panelClosedByShell.value = null;
    },
  };
}

/**
 * The id of the panel a screen makes for content a page puts in its
 * `content-details` slot: always on a page, and in a slideout when it has
 * panels as well.
 */
export const DETAILS_PANEL_ID = 'details';

/** The page’s panels, which persist from page to page, as the page shell does. */
export const screenPanels = createScreenPanels();

/** The nearest screen's panels: the page's, or a slideout's. */
export const ScreenPanelsKey: InjectionKey<ScreenPanels> =
  Symbol('screenPanels');

export function useScreenPanels(): ScreenPanels | null {
  return inject(ScreenPanelsKey, null);
}

/** What a page, or a panel on it, can do with its screen's details column. */
export interface DetailsPanelsControl {
  /** The open panel's id, or `null` when the column is folded to its rail. */
  readonly openPanelId: Readonly<ShallowRef<string | null>>;
  /** See {@link ScreenPanels.open}. */
  open(
    panelId: string,
    options?: {withFocus?: boolean; focus?: PanelFocusTarget}
  ): void;
  /** See {@link ScreenPanels.close}. */
  close(panelId: string, options?: {returnFocus?: boolean}): void;
}

/**
 * Opens and closes panels in the nearest screen's details column: the page's,
 * or a slideout's. `null` outside a screen.
 */
export function useDetailsPanels(): DetailsPanelsControl | null {
  const panels = useScreenPanels();

  if (!panels) {
    return null;
  }

  return {
    openPanelId: panels.openPanelId,
    open: (panelId, options) => panels.open(panelId, options),
    close: (panelId, options) => panels.close(panelId, options),
  };
}
