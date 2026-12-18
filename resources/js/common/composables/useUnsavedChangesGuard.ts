import {router} from '@inertiajs/vue3';
import {tryOnScopeDispose, useEventListener} from '@vueuse/core';
import {t} from '@craftcms/ui/utilities/translate';
import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';

let skipping = false;

/**
 * Warns before the page is left with unsaved changes: Inertia visits ask
 * first, and leaving any other way gets the browser's own prompt.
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
      !window.confirm(t('Any changes will be lost if you leave this page.'))
    ) {
      event.preventDefault();
    }
  });

  tryOnScopeDispose(removeNavigationGuard);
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
