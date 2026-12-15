/**
 * Screen reader announcements.
 *
 * A message goes to the live region of the topmost modal layer (a modal or
 * slideout), since everything behind it is hidden from assistive technology.
 * With no modal open it goes to the page's region: `#global-live-region` on
 * legacy pages, and `<LiveRegion>` (which renders {@link announcement}) on
 * Inertia pages.
 */

import {ref} from 'vue';
import {Garnish} from '@craftcms/garnish';
import {isModalDialog} from '@/common/utils/modal-dialog';

export interface AnnounceOptions {
  /** How long the message stays in the region, in milliseconds. */
  timeout: number;
}

/** The page-level announcement, for `<LiveRegion>` to render. */
export const announcement = ref<string | null>(null);

let clear: (() => void) | null = null;
let timer: ReturnType<typeof setTimeout> | null = null;

export function announce(
  message: string | null | undefined,
  options: Partial<AnnounceOptions> = {}
): void {
  if (!message) {
    return;
  }

  if (timer !== null) {
    clearTimeout(timer);
  }
  clear?.();

  const region = layerRegion() ?? document.getElementById('global-live-region');
  const delayed = region !== null && waiting.has(region);

  if (region) {
    // A line of its own, which replaces only the previous one of these, not
    // lines from `announceEach()` sharing the region
    const line = document.createElement('span');
    const write = () => {
      line.textContent = message;
      region.append(line);
    };
    const cancel = whenHeard(region, write);
    clear = () => {
      cancel();
      line.remove();
    };
  } else {
    announcement.value = message;
    clear = () => {
      announcement.value = null;
    };
  }

  timer = setTimeout(
    () => {
      clear?.();
      clear = null;
      timer = null;
    },
    (options.timeout || 5000) + (delayed ? NEW_REGION_DELAY : 0)
  );
}

/**
 * Announces `message` as a line of its own, removed after `timeout`, so
 * messages that arrive together are each heard rather than replacing each
 * other. It speaks in the top modal layer while one is open, since everything
 * behind it is hidden from assistive technology, and in `fallback` otherwise.
 */
export function announceEach(
  message: string | null | undefined,
  {fallback, timeout = 5000}: {fallback: Element; timeout?: number}
): void {
  if (!message) {
    return;
  }

  const region = layerRegion() ?? fallback;
  const write = () => {
    const line = document.createElement('p');
    line.textContent = message;
    region.append(line);
    setTimeout(() => line.remove(), timeout);
  };

  whenHeard(region, write);
}

/**
 * Writes waiting for a region just added to a layer to be heard, in the order
 * they arrived.
 */
const waiting = new WeakMap<Element, (() => void)[]>();

/**
 * Writes now, or, while `region` was only just added, once it can be heard,
 * after the writes already waiting for it. Returns a function that cancels a
 * write still waiting.
 */
function whenHeard(region: Element, write: () => void): () => void {
  const queue = waiting.get(region);

  if (!queue) {
    write();
    return () => {};
  }

  queue.push(write);
  return () => {
    const index = queue.indexOf(write);
    if (index !== -1) {
      queue.splice(index, 1);
    }
  };
}

/**
 * A visually hidden live region for announcements. It reads each line as it's
 * added, not every line still in it, which `role="status"` would otherwise do.
 */
export function createAnnouncementRegion(className = 'sr-only'): HTMLElement {
  const region = document.createElement('div');
  region.className = className;
  region.setAttribute('role', 'status');
  region.setAttribute('aria-atomic', 'false');

  return region;
}

/**
 * How long a region added to a layer waits before speaking, so screen readers
 * notice the region before its first message.
 */
const NEW_REGION_DELAY = 150;

/**
 * The top modal layer's live region, adding one if it has none, or `null`
 * with no modal layer open.
 */
function layerRegion(): Element | null {
  const layer = topLayer();

  if (!layer) {
    return null;
  }

  // Modals add theirs as a direct child; legacy slideouts to the inner `.slideout`
  const region = layer.querySelector(
    ':scope > [role="status"], :scope > .slideout > [role="status"]'
  );

  if (region) {
    return region;
  }

  const added = createAnnouncementRegion();
  added.dataset.liveRegion = '';
  layer.append(added);

  const queue: (() => void)[] = [];
  waiting.set(added, queue);
  setTimeout(() => {
    waiting.delete(added);
    for (const write of queue.splice(0)) {
      write();
    }
  }, NEW_REGION_DELAY);

  return added;
}

/**
 * Whether a modal layer is open: a modal `craft-dialog`, a slideout or a
 * legacy modal, which hide the page behind them from assistive technology.
 */
export function isModalLayerOpen(): boolean {
  return topLayer() !== null;
}

/** The modal layer on top: a modal dialog, or else a Garnish layer. */
function topLayer(): Element | null {
  return topDialog() ?? topModalLayer();
}

/**
 * `craft-dialog`s in the order they opened, which isn't their order in the
 * page: one added at startup, such as the session timeout prompt, can open
 * above one added later. Held weakly, since a dialog removed while open, as
 * `Modal.vue` removes its own, closes off the page where `craft-hide` doesn't
 * reach this document.
 */
let openedDialogs: WeakRef<Element>[] = [];

if (typeof document !== 'undefined') {
  const forget = (dialog: Element) => {
    openedDialogs = openedDialogs.filter((ref) => {
      const element = ref.deref();
      return element !== undefined && element !== dialog && element.isConnected;
    });
  };
  // Fired by the dialog itself, which `composedPath()` finds in a shadow root
  document.addEventListener('craft-show', (event) => {
    const dialog = event.composedPath()[0] as Element;
    forget(dialog);
    openedDialogs.push(new WeakRef(dialog));
  });
  document.addEventListener('craft-hide', (event) => {
    forget(event.composedPath()[0] as Element);
  });
}

/**
 * The open modal `craft-dialog` on top, if any. A native modal dialog sits
 * above everything else, Garnish's layers included.
 */
function topDialog(): Element | null {
  const isOpen = (element: Element) =>
    element.isConnected &&
    element.hasAttribute('open') &&
    isModalDialog(element);
  const opened = openedDialogs
    .map((ref) => ref.deref())
    .reverse()
    .find((element) => element !== undefined && isOpen(element));

  // Ones that opened without telling us, such as before this module loaded,
  // by their order in the page
  return (
    opened ??
    [...document.querySelectorAll('[open]')].reverse().find(isOpen) ??
    null
  );
}

function topModalLayer(): Element | null {
  // Legacy pages keep their layers in the legacy bundle's own manager
  const legacy = Object.getOwnPropertyDescriptor(window, 'Garnish')?.value as
    | {uiLayerManager?: typeof Garnish.uiLayerManager}
    | undefined;
  const manager = legacy?.uiLayerManager ?? Garnish.uiLayerManager;

  const container = manager?.highestModalLayer?.$container as
    | Element
    | {0?: Element}
    | null
    | undefined;

  // Layers from the legacy bundle hold a jQuery collection
  const element = container instanceof Element ? container : container?.[0];

  return element && document.contains(element) ? element : null;
}

/**
 * Points `Craft.cp.announce()` here, and listens for `craft:announce` events
 * from code that can't import this module.
 */
export function installAnnouncer(): void {
  window.addEventListener('craft:announce', (event) => {
    announce((event as CustomEvent<{message?: string}>).detail?.message);
  });

  const proto = (
    window as {Craft?: {CP?: {prototype: Record<string, unknown>}}}
  ).Craft?.CP?.prototype;

  if (proto) {
    proto.announce = (message: string) => announce(message);
  }
}
