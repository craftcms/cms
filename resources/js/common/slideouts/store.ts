import {markRaw, nextTick, reactive, shallowReadonly, toRaw} from 'vue';
import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
import {
  closestComposed,
  focusReturnFor,
  isFocusable,
  menuInvokerOf,
  type FocusReturnResolver,
} from '@craftcms/ui/utilities/focus-return';
import {t} from '@craftcms/ui/utilities/translate';
import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import {stackedPanels} from './panel-stack';
import {fetchSlideoutPage, type SlideoutPage} from './request';
import type {
  OpenSlideoutOptions,
  SlideoutInstance,
  SlideoutReloadOptions,
  SlideoutSaveResult,
} from './types';
import type {ScreenPageProps} from '@/common/composables/screen';

/**
 * The open slideout stack, outermost first.
 *
 * A module singleton rather than a composable: slideouts outlive the component
 * that opened them, and `SlideoutHost` renders the stack from outside the page
 * tree so an Inertia navigation underneath can't unmount it.
 */
const panels = reactive<SlideoutInstance[]>([]);

/** Closed panels, rendered only while they slide away. */
const leaving = reactive<SlideoutInstance[]>([]);

let nextId = 0;

type SlideoutPageLoader = (
  href: string,
  containerId: string
) => Promise<SlideoutPage>;

let loadSlideoutPage: SlideoutPageLoader = fetchSlideoutPage;

/** Override the page loader for callers that own the transport lifecycle. */
export function setSlideoutPageLoader(
  loader: SlideoutPageLoader = fetchSlideoutPage
): void {
  loadSlideoutPage = loader;
}

export function useSlideoutStack(): readonly SlideoutInstance[] {
  return shallowReadonly(panels);
}

export function slideoutPanels(): SlideoutInstance[] {
  return panels;
}

/** See {@link leaving}. */
export function leavingSlideoutPanels(): readonly SlideoutInstance[] {
  return leaving;
}

/** Stops rendering a closed panel, once it has slid away. */
export function slideoutLeft(id: string): void {
  const index = leaving.findIndex((panel) => panel.id === id);

  if (index !== -1) {
    leaving.splice(index, 1);
  }
}

export function findSlideout(id: string): SlideoutInstance | undefined {
  return panels.find((panel) => panel.id === id);
}

/**
 * Per-panel "does this have unsaved changes?" predicates, registered by
 * `SlideoutScreen` once it knows which kind of screen it's showing.
 *
 * The store owns the prompt rather than the shell because discarding isn't
 * only triggered by the close button: opening a slideout *replaces* whatever
 * is stacked above its opener, so a second double-click on an index would
 * otherwise throw away an edited panel with no warning.
 */
const dirtyChecks = new Map<string, () => boolean>();

export function setSlideoutDirtyCheck(
  id: string,
  check: (() => boolean) | null
): void {
  if (check) {
    dirtyChecks.set(id, check);
  } else {
    dirtyChecks.delete(id);
  }
}

/**
 * Per-panel waits for the screen's own saves already on their way, registered
 * by screens that save in the background. A user-initiated close awaits them
 * before its `beforeClose` hook, which may delete what the screen was saving.
 */
const settlers = new Map<string, () => Promise<unknown> | null>();

export function setSlideoutSettle(
  id: string,
  settle: (() => Promise<unknown> | null) | null
): void {
  if (settle) {
    settlers.set(id, settle);
  } else {
    settlers.delete(id);
  }
}

/**
 * Panels whose screens are saving. They stay open until the save finishes, so
 * its result isn't lost with them, except when closed with `force`.
 */
const busyPanels = new Set<string>();

export function setSlideoutBusy(id: string, busy: boolean): void {
  if (busy) {
    busyPanels.add(id);
  } else {
    busyPanels.delete(id);
  }
}

function anyDirty(ids: string[]): boolean {
  return ids.some((id) => {
    try {
      return Boolean(
        findSlideout(id)?.confirmClose?.() || dirtyChecks.get(id)?.()
      );
    } catch {
      // A broken predicate must not wedge the panel shut.
      return false;
    }
  });
}

/** Whether any of the panels is saving, which keeps them open. */
function anyBusy(ids: string[]): boolean {
  return ids.some((id) => busyPanels.has(id));
}

/** Resolves with false when the user chooses to keep editing. */
function confirmDiscard(): Promise<boolean> {
  return confirmInDialog({
    label: t('Discard changes'),
    message: t(
      'Are you sure you want to close this screen? Any changes will be lost.'
    ),
    confirmLabel: t('Discard'),
  });
}

/**
 * Open a screen in a slideout.
 *
 * Resolves to `null` when the panel it would have replaced had unsaved changes
 * and the user chose to keep editing.
 */
export async function openSlideout(
  href: string,
  options: OpenSlideoutOptions = {}
): Promise<SlideoutInstance | null> {
  const opener =
    options.opener ??
    (document.activeElement instanceof HTMLElement
      ? document.activeElement
      : null);

  // Opening a slideout replaces whatever is stacked above whatever opened it.
  // Double-clicking a second row on an index swaps the panel rather than
  // stacking a second one; opening from inside a panel nests below it.
  const discarded = discardPanels(panelsReplacedBy(opener));
  if (discarded !== true && !(await discarded)) {
    return null;
  }

  const id = `slideout-${++nextId}`;

  const panel = reactive<SlideoutInstance>({
    id,
    containerId: id,
    href,
    component: null,
    props: {},
    loading: true,
    error: null,
    opener,
    returnFocus: options.returnFocus,
    onSaved: options.onSaved ?? null,
    onClosed: options.onClosed ?? null,
    confirmClose: options.confirmClose,
    beforeClose: options.beforeClose,
    nestedOwnerId: options.nestedOwnerId,
    prepareNestedOwner: options.prepareNestedOwner,
    width: options.width ?? null,
  });

  panels.push(panel);
  rememberFocusReturn(panel);

  await loadInto(panel);

  return panel;
}

/**
 * Open a locally-built component in a slideout, without fetching a screen.
 *
 * `openSlideout()` covers the normal case — a CP screen that lives at a URL.
 * Some panels have no URL to fetch: the field layout designer builds its
 * settings form by POSTing the layout being edited, which is unsaved client
 * state. Those supply the component and props themselves.
 *
 * The panel is otherwise identical, so stacking, the shade, focus handling,
 * Escape and dirty-checking all behave the same. `reload()` is a no-op: there
 * is nothing to re-fetch.
 */
export async function openSlideoutWith(
  component: InertiaPageComponent,
  props: ScreenPageProps = {},
  options: OpenSlideoutOptions = {}
): Promise<SlideoutInstance | null> {
  const opener =
    options.opener ??
    (document.activeElement instanceof HTMLElement
      ? document.activeElement
      : null);

  const discarded = discardPanels(panelsReplacedBy(opener));
  if (discarded !== true && !(await discarded)) {
    return null;
  }

  const id = `slideout-${++nextId}`;

  const panel = reactive<SlideoutInstance>({
    id,
    containerId: id,
    href: '',
    // Raw: a component definition only renders, and making it reactive costs
    // a deep proxy (and a Vue warning) for nothing.
    component: markRaw(component),
    props,
    loading: false,
    error: null,
    opener,
    returnFocus: options.returnFocus,
    onSaved: options.onSaved ?? null,
    onClosed: options.onClosed ?? null,
    confirmClose: options.confirmClose,
    beforeClose: options.beforeClose,
    nestedOwnerId: options.nestedOwnerId,
    width: options.width ?? null,
  });

  panels.push(panel);
  rememberFocusReturn(panel);

  return panel;
}

/**
 * The panel an element lives in, or `null` if it's on the base page. Looks past
 * shadow roots, as an opener can be a control inside a web component, and from
 * a popover to its invoker, as a popover can be mounted on `<body>`.
 */
function originPanel(opener: HTMLElement | null): string | null {
  const seen = new Set<Element>();

  for (
    let node: HTMLElement | null = opener;
    node && !seen.has(node);
    node = menuInvokerOf(node)
  ) {
    seen.add(node);
    const panel = closestComposed(node, '[data-slideout-id]');

    if (panel) {
      return panel.dataset.slideoutId ?? null;
    }
  }

  return null;
}

/** Ids of the panels stacked above `panelId`, or all of them for `null`. */
function panelsAbove(panelId: string | null): string[] {
  const index = panelId
    ? panels.findIndex((panel) => panel.id === panelId)
    : -1;

  return panels.slice(index + 1).map((panel) => panel.id);
}

/** Ids of the panels a slideout opened from `opener` takes the place of. */
function panelsReplacedBy(opener: HTMLElement | null): string[] {
  const origin = originPanel(opener);

  if (origin) {
    return panelsAbove(origin);
  }

  // A legacy jQuery slideout has no `data-slideout-id`, but it's still a panel
  // in the shared stack: only Vue panels on top of it get replaced, not the
  // ones it was opened over.
  const stack = stackedPanels();
  const legacyIndex = opener
    ? stack.findIndex((panel) => panel.element.contains(opener))
    : -1;

  if (legacyIndex === -1) {
    return panelsAbove(null);
  }

  return panels
    .filter(
      (panel) =>
        stack.findIndex((p) => p.element.dataset.slideoutId === panel.id) >
        legacyIndex
    )
    .map((panel) => panel.id);
}

/**
 * Close the given panels, asking first if any have unsaved changes.
 *
 * Returns true once they're closed, or false when one is saving. When it has
 * to ask, it returns a promise instead, which resolves with false if the user
 * declined. Nothing is closed unless the result is true.
 */
function discardPanels(
  ids: string[],
  {force = false} = {}
): boolean | Promise<boolean> {
  if (!ids.length) {
    return true;
  }

  if (!force && anyBusy(ids)) {
    return false;
  }

  if (!force && (anyDirty(ids) || anyBeforeClose(ids))) {
    const confirmed = anyDirty(ids) ? confirmDiscard() : Promise.resolve(true);
    return confirmed.then(
      async (confirmed) =>
        confirmed &&
        (await runBeforeClose(ids)) &&
        discardPanels(ids, {force: true})
    );
  }

  for (const id of [...ids].reverse()) {
    // No focus restore: a new panel is about to take focus, and handing it
    // back to the old opener first makes it flicker.
    removePanel(id, {restoreFocus: false});
  }

  return true;
}

/**
 * Tell the opener its screen saved. See {@link SlideoutController.saved} for
 * what the return value means.
 */
export function notifySlideoutSaved(
  id: string,
  result: SlideoutSaveResult = {}
): boolean {
  const handler = findSlideout(id)?.onSaved;

  if (!handler) {
    return false;
  }

  handler(result);

  return true;
}

export async function reloadSlideout(
  id: string,
  options?: SlideoutReloadOptions
): Promise<void> {
  const panel = findSlideout(id);

  // Local panels (see openSlideoutWith) have nothing to re-fetch.
  if (panel && panel.href) {
    await loadInto(panel, options);
  }
}

/**
 * Close a panel.
 *
 * Prompts first if it — or anything nested inside it — has unsaved changes.
 * Pass `force` for programmatic closes that follow a successful save, where
 * the form may still look dirty until the page behind reloads.
 */
export function closeSlideout(
  id: string,
  {force = false} = {}
): void | Promise<void> {
  const index = panels.findIndex((panel) => panel.id === id);

  if (index === -1) {
    return;
  }

  // Closing a panel takes anything stacked on top of it with it — those were
  // opened from inside it and have nowhere to sit once it's gone. Ask about
  // all of them at once rather than prompting per panel.
  const closing = panels.slice(index).map((p) => p.id);
  if (!force && anyBusy(closing)) {
    return;
  }

  if (!force && anyDirty(closing)) {
    return confirmDiscard().then((confirmed) => {
      if (confirmed) {
        return finishClosing(id, closing);
      }
    });
  }

  if (!force) {
    return finishClosing(id, closing);
  }

  void discardPanels(panelsAbove(id), {force: true});
  removePanel(id);
}

/** Closes panels the user chose to close, once their `beforeClose` hooks let them. */
function finishClosing(id: string, closing: string[]): void | Promise<void> {
  if (!anyBeforeClose(closing)) {
    return closeSlideout(id, {force: true});
  }

  return runBeforeClose(closing).then((closed) => {
    if (closed) {
      void closeSlideout(id, {force: true});
    }
  });
}

function anyBeforeClose(ids: string[]): boolean {
  return ids.some((id) => findSlideout(id)?.beforeClose);
}

/**
 * Runs the panels' `beforeClose` hooks, innermost first. Resolves with false
 * if one vetoes, which leaves that panel and the ones below it open.
 */
async function runBeforeClose(ids: string[]): Promise<boolean> {
  // A save can start while the discard prompt is open
  if (anyBusy(ids)) {
    return false;
  }

  // Busy, so they can't be closed again meanwhile, and closing, so their
  // screens stop saving
  const closing = ids.map(findSlideout);
  ids.forEach((id) => setSlideoutBusy(id, true));
  closing.forEach((panel) => panel && (panel.closing = true));

  let closed = false;

  try {
    // Every closing screen's saves, including an owner's, which can write its
    // nested elements, land before any hook deletes one
    const settling = ids
      .map((id) => settlers.get(id)?.())
      .filter((saving) => saving);
    if (settling.length) {
      await Promise.all(settling);
    }

    for (const id of [...ids].reverse()) {
      const beforeClose = findSlideout(id)?.beforeClose;

      if (beforeClose && (await beforeClose()) === false) {
        // The panels above it already let go. Removing them innermost first
        // leaves focus with the opener of the lowest, in the surviving panel.
        for (const above of panelsAbove(id).reverse()) {
          removePanel(above);
        }
        return false;
      }
    }

    closed = true;
    return true;
  } finally {
    ids.forEach((id) => setSlideoutBusy(id, false));
    // Departing panels stay closing until they're gone, so their screens
    // don't save what the user just discarded
    if (!closed) {
      closing.forEach(
        (panel) => panel && findSlideout(panel.id) && (panel.closing = false)
      );
    }
  }
}

function removePanel(id: string, {restoreFocus = true} = {}): void {
  const index = panels.findIndex((panel) => panel.id === id);

  if (index === -1) {
    return;
  }

  const [panel] = panels.splice(index, 1);
  if (panel) leaving.push(panel);
  dirtyChecks.delete(id);
  settlers.delete(id);
  busyPanels.delete(id);
  panel?.onClosed?.();

  if (restoreFocus && panel) {
    // Focus has to go somewhere deliberate — the panel that owned it is gone.
    returnFocusFrom(panel)?.focus?.();
  }

  focusFallbacks.delete(id);
}

/**
 * Fallbacks for where focus goes when a panel closes, captured as it opens,
 * while the opener's menus and the panel it was opened from are still intact.
 */
const focusFallbacks = new Map<
  string,
  {opener: FocusReturnResolver; originPanelId: string | null}
>();

function rememberFocusReturn(panel: SlideoutInstance): void {
  focusFallbacks.set(panel.id, {
    opener: focusReturnFor(panel.opener),
    originPanelId: originPanel(panel.opener),
  });
}

/**
 * Where focus goes when `panel` closes, trying in order:
 *
 * 1. What its `returnFocus` says.
 * 2. The opener, or the button of the menu it sat in once that has closed.
 * 3. The panel it was opened from.
 *
 * Each has to be able to take focus, so a hidden opener is never "focused".
 */
function returnFocusFrom(panel: SlideoutInstance): HTMLElement | null {
  const fallbacks = focusFallbacks.get(panel.id);

  const target = panel.returnFocus?.(panel.opener);

  if (isFocusable(target)) {
    return target;
  }

  const opener = fallbacks?.opener() ?? null;

  if (opener) {
    return opener;
  }

  const origin = fallbacks?.originPanelId
    ? document.querySelector<HTMLElement>(
        `[data-slideout-id="${CSS.escape(fallbacks.originPanelId)}"]`
      )
    : null;

  return isFocusable(origin) ? origin : null;
}

/**
 * Tear the whole stack down. Programmatic, so it doesn't prompt — user-driven
 * dismissal goes through {@link closeSlideout}.
 */
export function closeAllSlideouts(): void {
  while (panels.length) {
    void closeSlideout(panels[panels.length - 1]!.id, {force: true});
  }

  // Gone at once, rather than sliding away.
  leaving.splice(0);
}

/**
 * Each panel's newest load. A load that a newer one supersedes, such as a
 * reload that was in flight when the panel paged on, waits for that one
 * rather than showing its stale response.
 */
const latestLoads = new WeakMap<object, Promise<void>>();

/** Fetches a panel's screen into it, as opening or reloading it does. */
export function loadInto(
  panel: SlideoutInstance,
  options: SlideoutReloadOptions = {}
): Promise<void> {
  const key = toRaw(panel);
  const load = fetchInto(panel, options, () => latestLoads.get(key) !== load);
  latestLoads.set(key, load);

  return load;
}

async function fetchInto(
  panel: SlideoutInstance,
  {preserveState = false, href}: SlideoutReloadOptions,
  superseded: () => boolean
): Promise<void> {
  const key = toRaw(panel);

  if (href) {
    panel.href = href;
  }

  // Without the spinner, which takes the screen's place and unmounts it. A
  // panel already showing a spinner or an error has no screen to keep, so it
  // loads as usual, clearing them.
  if (preserveState && !panel.loading && !panel.error) {
    let page: SlideoutPage;

    try {
      page = await loadSlideoutPage(panel.href, panel.containerId);
    } catch (error) {
      // A newer load decides what the panel shows, so a stale failure
      // mustn't set off the caller's fallback.
      if (superseded()) {
        return latestLoads.get(key);
      }

      throw error;
    }

    if (superseded()) {
      return latestLoads.get(key);
    }

    panel.component = markRaw(page.component);
    panel.props = page.props;
    // Resolves once the screen has rendered them.
    await nextTick();

    return;
  }

  panel.loading = true;
  panel.error = null;

  try {
    const page = await loadSlideoutPage(panel.href, panel.containerId);

    if (superseded()) {
      return latestLoads.get(key);
    }

    panel.component = markRaw(page.component);
    panel.props = page.props;
  } catch (error) {
    if (superseded()) {
      return latestLoads.get(key);
    }

    // A navigation fallback (stale assets, non-Inertia screen) already
    // redirected; leaving the panel in an error state would flash it first.
    panel.error =
      error instanceof Error ? error.message : 'Failed to load the screen.';
  } finally {
    if (!superseded()) {
      panel.loading = false;
    }
  }
}
