import {prefixedKey} from '@/common/composables/useStorage';

const STORAGE_KEY = 'collapsedSections';

function storedStates(): Record<string, boolean> {
  try {
    const states: unknown = JSON.parse(
      window.localStorage.getItem(prefixedKey(STORAGE_KEY)) ?? '{}'
    );

    return states instanceof Object && !Array.isArray(states)
      ? (states as Record<string, boolean>)
      : {};
  } catch {
    // Private browsing, or a malformed value: treat as nothing remembered.
    return {};
  }
}

/**
 * Whether the user left a section open, by its layout element's UID, or
 * `undefined` if they haven't opened or closed it.
 */
export function collapsedState(
  uid: string | null | undefined
): boolean | undefined {
  const open = uid ? storedStates()[uid] : undefined;

  return open === true || open === false ? open : undefined;
}

export function rememberCollapsedState(
  uid: string | null | undefined,
  open: boolean
): void {
  if (!uid) {
    return;
  }

  try {
    window.localStorage.setItem(
      prefixedKey(STORAGE_KEY),
      JSON.stringify({...storedStates(), [uid]: open})
    );
  } catch {
    // It's a convenience; failing to remember it isn't worth surfacing.
  }
}
