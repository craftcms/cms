import {router} from '@inertiajs/vue3';
import {tryOnScopeDispose, useEventListener} from '@vueuse/core';
import {t} from '@craftcms/ui/utilities/translate';
import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';

let skipping = false;

/** The guarded screens' checks, for Back/Forward. */
const historyGuards = new Set<() => boolean>();

/**
 * Warns before the page is left with unsaved changes: Inertia visits and
 * Back/Forward ask first, and leaving any other way gets the browser's own
 * prompt.
 *
 * A visit that reloads the page while preserving its state loses nothing, so
 * it goes ahead without asking.
 */
export function useUnsavedChangesGuard(hasUnsavedChanges: () => boolean): void {
  useEventListener(window, 'beforeunload', (event) => {
    if (hasUnsavedChanges()) {
      event.preventDefault();
    }
  });

  historyGuards.add(hasUnsavedChanges);
  tryOnScopeDispose(() => historyGuards.delete(hasUnsavedChanges));

  const removeNavigationGuard = router.on('before', (event) => {
    const visit = event.detail.visit;

    if (
      !skipping &&
      visit.method === 'get' &&
      !visit.prefetch &&
      !(
        visit.preserveState === true &&
        visit.url.pathname === window.location.pathname
      ) &&
      hasUnsavedChanges() &&
      // The visit goes ahead unless this handler cancels it synchronously,
      // so this can't wait for an in-page dialog.
      !confirmLeaving()
    ) {
      event.preventDefault();
    }
  });

  tryOnScopeDispose(removeNavigationGuard);
}

function confirmLeaving(): boolean {
  return window.confirm(t('Any changes will be lost if you leave this page.'));
}

/**
 * Asks before Back/Forward replaces a guarded page. Inertia renders history
 * entries on `popstate` without a `before` event, and the browser doesn't fire
 * `beforeunload` for them.
 *
 * This catches `popstate` before Inertia does and, if the person stays,
 * traverses back to the entry they left, which keeps the Forward history
 * intact. Browsers without the Navigation API go ahead unguarded, since they
 * can't tell which way to go back.
 *
 * Canceling the traversal from the `navigate` event would keep the URL from
 * changing while the person decides, but WebKit still moves its own place in
 * the history, so a later Back skips entries.
 *
 * Call it before Inertia starts: listeners on `window` run in the order
 * they're added, even capturing ones, and this one has to run first.
 */
export function installUnsavedChangesHistoryGuard(): void {
  if (!('navigation' in window)) {
    return;
  }

  const hasUnsavedChanges = () =>
    [...historyGuards].some((hasChanges) => hasChanges());

  /** The entry the current traversal is leaving. */
  let fromKey: string | null = null;
  /** Whether this guard is traversing back to the entry the person left. */
  let returning = false;

  navigation.addEventListener('navigate', (event) => {
    if (!returning && event.navigationType === 'traverse') {
      fromKey = navigation.currentEntry?.key ?? null;
    }
  });

  window.addEventListener('popstate', (event) => {
    if (returning) {
      returning = false;
      event.stopImmediatePropagation();
      return;
    }

    const key = fromKey;
    fromKey = null;

    if (
      key === null ||
      // Inertia leaves the page alone for an entry without its state.
      !event.state?.page ||
      !hasUnsavedChanges() ||
      confirmLeaving()
    ) {
      return;
    }

    event.stopImmediatePropagation();
    returning = true;
    navigation.traverseTo(key).committed?.catch(() => {
      returning = false;
    });
  });
}

/** Runs `callback` without asking about the visits it makes, for a caller that already asked. */
export function withoutUnsavedChangesGuard<T>(callback: () => T): T {
  skipping = true;

  try {
    return callback();
  } finally {
    skipping = false;
  }
}

export function confirmDiscardingChanges(): Promise<boolean> {
  return confirmInDialog({
    label: t('Discard changes'),
    message: t('Are you sure you want to discard your changes?'),
    confirmLabel: t('Discard'),
  });
}

/**
 * Handles a `craft-before-tab-show` event for a tab that would leave unsaved
 * changes behind, such as one without a Save button: asks first, and once the
 * person agrees, discards the changes and shows the tab.
 */
export function confirmTabDiscardingChanges(
  event: Event,
  discard: () => void
): void {
  event.preventDefault();

  const strip = event.currentTarget as HTMLElement & {
    selectedIndex: number;
    tabs: HTMLElement[];
    updateComplete: Promise<boolean>;
  };
  const {index} = (event as CustomEvent<{index: number}>).detail;

  void confirmDiscardingChanges().then(async (confirmed) => {
    if (confirmed) {
      discard();
      strip.selectedIndex = index;
      // A tab picked from the overflow menu stays hidden until the strip updates.
      await strip.updateComplete;
    }

    strip.tabs[strip.selectedIndex]?.focus();
  });
}
