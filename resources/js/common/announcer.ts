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

  const layer = layerRegion();
  const region = layer?.region ?? document.getElementById('global-live-region');

  if (region) {
    // A line of its own, which replaces only the previous one of these, not
    // lines from `announceEach()` sharing the region
    const line = document.createElement('span');
    const write = () => {
      line.textContent = message;
      region.append(line);
    };
    const cancel = whenHeard(layer, write);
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
    (options.timeout || 5000) + (layer?.created ? NEW_REGION_DELAY : 0)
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

  const layer = layerRegion();
  const region = layer?.region ?? fallback;
  const write = () => {
    const line = document.createElement('p');
    line.textContent = message;
    region.append(line);
    setTimeout(() => line.remove(), timeout);
  };

  whenHeard(layer, write);
}

/**
 * Writes now, or once a region just added to a layer can be heard. Returns a
 * function that cancels a write still waiting.
 */
function whenHeard(
  layer: {created: boolean} | null,
  write: () => void
): () => void {
  if (!layer?.created) {
    write();
    return () => {};
  }

  const pending = setTimeout(write, NEW_REGION_DELAY);
  return () => clearTimeout(pending);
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
function layerRegion(): {region: Element; created: boolean} | null {
  const layer = topLayer();

  if (!layer) {
    return null;
  }

  // Modals add theirs as a direct child; legacy slideouts to the inner `.slideout`
  const region = layer.querySelector(
    ':scope > [role="status"], :scope > .slideout > [role="status"]'
  );

  if (region) {
    return {region, created: false};
  }

  const added = document.createElement('div');
  added.className = 'sr-only';
  added.setAttribute('role', 'status');
  // Reads each line as it's added, not every line still in the region
  added.setAttribute('aria-atomic', 'false');
  added.dataset.liveRegion = '';
  layer.append(added);

  return {region: added, created: true};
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
 * Whether `element` is a modal `craft-dialog`, open or not, or a component
 * built on one under its own name, such as the element selector modal or a
 * plugin's dialog.
 */
export function isModalDialog(element: Element): boolean {
  const CraftDialog = customElements.get('craft-dialog');

  return (
    CraftDialog !== undefined &&
    element instanceof CraftDialog &&
    !element.hasAttribute('non-modal')
  );
}

/**
 * The open modal `craft-dialog` on top, if any. A native modal dialog sits
 * above everything else, Garnish's layers included.
 */
function topDialog(): Element | null {
  const dialogs = [...document.querySelectorAll('[open]')].filter(
    isModalDialog
  );

  return dialogs[dialogs.length - 1] ?? null;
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
