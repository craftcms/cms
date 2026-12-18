import {monitorForElements} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import {disableNativeDragPreview} from '@atlaskit/pragmatic-drag-and-drop/utils/disable-native-drag-preview';
import {preserveOffsetOnSource} from '@atlaskit/pragmatic-drag-and-drop/utils/preserve-offset-on-source';
import {setCustomNativeDragPreview} from '@atlaskit/pragmatic-drag-and-drop/utils/set-custom-native-drag-preview';
import type {Input} from '@atlaskit/pragmatic-drag-and-drop/types';

/**
 * Clones `element` for a drag preview. `cloneNode()` copies attributes but not
 * properties, so web components in the clone would lose what was set on them
 * as properties (a color select's `value`, a slide picker's `min` and `max`)
 * and render as if new. Their reactive properties are copied across too,
 * before the clone is connected. Internal state is left behind.
 */
function cloneForDragPreview(element: HTMLElement): HTMLElement {
  const preview = element.cloneNode(true);
  if (!(preview instanceof HTMLElement)) {
    throw new Error('Expected an HTML drag preview.');
  }

  type Properties = Map<PropertyKey, {state?: boolean} | undefined>;
  const propertiesOf = (el: Element) =>
    (el.constructor as {elementProperties?: Properties}).elementProperties;
  // A component may add children of its own as it's cloned, so each one is
  // paired with the original of the same tag in the same place among them.
  const components = (root: Element) => {
    const byTag = new Map<string, Element[]>();

    for (const el of [root, ...root.querySelectorAll('*')]) {
      if (propertiesOf(el)) {
        byTag.set(el.localName, [...(byTag.get(el.localName) ?? []), el]);
      }
    }

    return byTag;
  };
  const clones = components(preview);

  for (const [tag, sources] of components(element)) {
    sources.forEach((source, index) => {
      const clone = clones.get(tag)?.[index];

      if (!clone) {
        return;
      }

      for (const [name, options] of propertiesOf(source)!) {
        if (options?.state) {
          continue;
        }

        try {
          (clone as unknown as Record<PropertyKey, unknown>)[name] = (
            source as unknown as Record<PropertyKey, unknown>
          )[name];
        } catch {
          // A read-only property; the clone keeps its own.
        }
      }
    });
  }

  return preview;
}

/**
 * How strongly a helper is drawn to the slot the item would land in, and how
 * far it lags behind its target each frame, as Garnish's sorts set them
 * (`magnetStrength`, `helperLagBase`). The pull is a little weaker than
 * Garnish's 4.
 */
const MAGNET_STRENGTH = 3.6;
const HELPER_LAG = 1.5;
/** How long a helper takes to settle into the item once it's let go. */
const RETURN_DURATION = 100;

/** Whether a computed color hides what's behind it: it has no alpha below 1. */
const isOpaque = (color: string) =>
  color !== 'transparent' && !color.startsWith('rgba') && !color.includes('/');

/** The element's parent as it's rendered, crossing out of shadow roots. */
const renderedParent = (element: Element): Element | null =>
  element.parentElement ?? (element.getRootNode() as ShadowRoot).host ?? null;

/**
 * The background an item shows in place, when it doesn't paint one of its
 * own, such as a Matrix block, whose see-through card shows the page behind
 * it: the closest opaque background behind it, and the corners of the item's
 * box.
 * The box is the item, or an element inside it, through shadow roots, that
 * fills it. Null when the box paints its own background.
 */
function backdropFor(
  element: HTMLElement
): {color: string; radius: string} | null {
  const {width, height} = element.getBoundingClientRect();
  let radius = '0px';

  for (let box: Element | null = element; box;) {
    const rect = box.getBoundingClientRect();
    if (
      Math.abs(rect.width - width) > 1 ||
      Math.abs(rect.height - height) > 1
    ) {
      break;
    }

    const style = getComputedStyle(box);
    if (isOpaque(style.backgroundColor)) {
      return null;
    }
    if (
      radius === '0px' &&
      style.borderRadius &&
      style.borderRadius !== '0px'
    ) {
      radius = style.borderRadius;
    }

    box = box.shadowRoot?.firstElementChild ?? box.firstElementChild;
  }

  for (
    let ancestor = renderedParent(element);
    ancestor;
    ancestor = renderedParent(ancestor)
  ) {
    const color = getComputedStyle(ancestor).backgroundColor;
    if (isOpaque(color)) {
      return {color, radius};
    }
  }

  return null;
}

/**
 * A copy of `element` to drag around, at its size. A table row is drawn in a
 * table of its own, its cells as wide as they are in place.
 */
function createHelper(element: HTMLElement, rect: DOMRect): HTMLElement {
  const clone = cloneForDragPreview(element);
  clone.removeAttribute('id');
  clone.querySelectorAll('[id]').forEach((el) => el.removeAttribute('id'));
  // So a radio button's clone can't uncheck the original. Only form
  // controls: an icon's `name` is the icon it draws.
  clone
    .querySelectorAll(':is(input, select, textarea, button)[name]')
    .forEach((el) => el.removeAttribute('name'));
  clone.classList.remove('cp-drag-source', 'cp-drag-lifted');
  clone.style.margin = '0';
  clone.style.boxSizing = 'border-box';
  clone.style.width = `${rect.width}px`;
  clone.style.height = `${rect.height}px`;

  const backdrop = backdropFor(element);
  if (backdrop) {
    clone.style.backgroundColor = backdrop.color;
    clone.style.borderRadius = backdrop.radius;
  }

  if (!(element instanceof HTMLTableRowElement)) {
    return clone;
  }

  const sourceTable = element.closest('table')!;
  const table = sourceTable.cloneNode(false) as HTMLTableElement;
  table.removeAttribute('id');
  table.style.width = `${sourceTable.getBoundingClientRect().width}px`;
  table.style.tableLayout = 'fixed';
  table.style.margin = '0';

  [...clone.children].forEach((cell, index) => {
    const previewCell = cell as HTMLElement;
    previewCell.style.boxSizing = 'border-box';
    previewCell.style.width = `${element.cells[index]!.getBoundingClientRect().width}px`;
  });

  table.createTBody().appendChild(clone);

  return table;
}

/**
 * Where a helper goes: within the closest custom element that renders its
 * children itself, whose tag its styles may select, or else the page's body.
 * It's drawn in the top layer either way.
 */
function helperContainer(element: HTMLElement): Element {
  for (
    let ancestor = element.parentElement;
    ancestor && ancestor !== document.body;
    ancestor = ancestor.parentElement
  ) {
    if (ancestor.localName.includes('-') && !ancestor.shadowRoot) {
      return ancestor;
    }
  }

  return document.body;
}

/**
 * Wraps `copy` in hollow copies of `element`'s ancestors below `container`,
 * so styles that select the item by its ancestors (`.groups > .group`, say)
 * still reach it. They take no space of their own (`display: contents`),
 * custom elements among them become plain `div`s, so they don't render
 * themselves.
 */
function withAncestors(
  copy: HTMLElement,
  element: HTMLElement,
  container: Element
): HTMLElement {
  let wrapped = copy;

  for (
    let ancestor = element.parentElement;
    ancestor && ancestor !== container;
    ancestor = ancestor.parentElement
  ) {
    const wrapper = ancestor.localName.includes('-')
      ? document.createElement('div')
      : (ancestor.cloneNode(false) as HTMLElement);

    if (wrapper.localName === 'div' && ancestor.localName.includes('-')) {
      for (const {name, value} of ancestor.attributes) {
        wrapper.setAttribute(name, value);
      }
    }

    // Nor can scripts find them by their ids or data attributes mid-drag.
    // Vue's scoped style attributes stay.
    for (const {name} of [...wrapper.attributes]) {
      if (
        name === 'id' ||
        (name.startsWith('data-') && !name.startsWith('data-v-'))
      ) {
        wrapper.removeAttribute(name);
      }
    }
    wrapper.style.setProperty('display', 'contents', 'important');
    wrapper.append(wrapped);
    wrapped = wrapper;
  }

  return wrapped;
}

/**
 * Where a helper is drawn toward: the drag's shadow, wherever it is now.
 * In line mode, where the item stays put while it's dragged, it's the drop
 * line, with the copy centered on it, or the item it would be dropped into,
 * with the copy at its top. Null when none is drawn, as when the item is
 * lifted, or it's over a spot it can't be dropped, and the copy just follows
 * the pointer.
 */
function slotFor(element: HTMLElement): {left: number; top: number} | null {
  const root = element.getRootNode() as Document | ShadowRoot;
  const shadow = root.querySelector('.cp-drag-shadow');

  if (shadow?.getClientRects().length) {
    return shadow.getBoundingClientRect();
  }

  const rect = element.getBoundingClientRect();
  const visible = (selector: string) =>
    [...root.querySelectorAll(selector)].find(
      (target) => target !== element && target.getClientRects().length
    );
  const line = visible('.drop-indicator');

  if (line) {
    const lineRect = line.getBoundingClientRect();

    return line.matches('.drop-indicator--left, .drop-indicator--right')
      ? {
          left: lineRect.left + lineRect.width / 2 - rect.width / 2,
          top: rect.top,
        }
      : {
          left: rect.left,
          top: lineRect.top + lineRect.height / 2 - rect.height / 2,
        };
  }

  const into = visible('.cp-drop-target, .row--drop-child');

  return into ? {left: rect.left, top: into.getBoundingClientRect().top} : null;
}

/**
 * How much more the copies after the first lag in all, as Garnish's
 * `helperLagIncrementDividend`.
 */
const STACK_LAG = 1.5;

/**
 * How far each copy after the first sits from the one before it, down and
 * along, as Garnish's `helperSpacingX`/`Y`: the `--c-stack-spacing` the
 * notification stack also uses, in pixels.
 */
function stackSpacing(container: Element): number {
  const probe = document.createElement('div');
  probe.style.cssText =
    'position: absolute; visibility: hidden; inline-size: var(--c-stack-spacing, 0.5rem)';
  container.append(probe);
  const spacing = probe.getBoundingClientRect().width;
  probe.remove();

  return spacing;
}

/**
 * Drags a copy of `element` that's drawn toward the slot it would land in,
 * as Garnish's helpers were, in place of the browser's drag image, which
 * can't be moved once it's set. It follows the pointer part of the way from
 * the slot ({@link MAGNET_STRENGTH}), easing toward its target each frame,
 * and settles into the item once it's let go.
 *
 * The items in `stack`, dragged along with it, follow as a stack of copies
 * behind it, each a little further down and along, and a little slower.
 */
function startMagneticHelper(
  element: HTMLElement,
  input: Input,
  stack: HTMLElement[] = [],
  opacity = 1
): void {
  const rect = element.getBoundingClientRect();
  const offsetX = input.clientX - rect.left;
  const offsetY = input.clientY - rect.top;
  const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const container = helperContainer(element);
  const sources = [element, ...stack.filter((item) => item !== element)];
  const lagIncrement =
    sources.length > 1 ? STACK_LAG / (sources.length - 1) : 0;
  const spacing = sources.length > 1 ? stackSpacing(container) : 0;
  let pointerX = input.clientX;
  let pointerY = input.clientY;
  let frame = 0;

  const helpers = sources.map((source, index) => {
    const sourceRect = source.getBoundingClientRect();
    const helper = document.createElement('div');
    helper.className = 'cp-drag-helper';
    helper.setAttribute('aria-hidden', 'true');
    helper.inert = true;
    // In the top layer, above any popover or dialog the item is in.
    helper.popover = 'manual';
    if (opacity !== 1) {
      helper.style.opacity = String(opacity);
    }
    helper.append(
      withAncestors(createHelper(source, sourceRect), source, container)
    );

    return {
      source,
      element: helper,
      index,
      x: sourceRect.left,
      y: sourceRect.top,
      lag: reducedMotion ? 1 : HELPER_LAG + lagIncrement * index,
    };
  });

  // Last first, so the grabbed item's copy is drawn on top.
  for (const helper of [...helpers].reverse()) {
    container.append(helper.element);
    helper.element.showPopover();
  }

  const place = () => {
    for (const {element: helper, x, y} of helpers) {
      helper.style.transform = `translate(${x}px, ${y}px)`;
    }
  };

  const tick = () => {
    let targetX = pointerX - offsetX;
    let targetY = pointerY - offsetY;
    const slot = slotFor(element);

    if (slot) {
      targetX = slot.left + (targetX - slot.left) / MAGNET_STRENGTH;
      targetY = slot.top + (targetY - slot.top) / MAGNET_STRENGTH;
    }

    for (const helper of helpers) {
      const offset = spacing * helper.index;
      helper.x += (targetX + offset - helper.x) / helper.lag;
      helper.y += (targetY + offset - helper.y) / helper.lag;
    }
    place();
    frame = requestAnimationFrame(tick);
  };

  const stop = () => {
    cancelAnimationFrame(frame);
    stopMonitoring();

    // After the list has moved the items, or put them back.
    requestAnimationFrame(() => {
      for (const {source, element: helper, x, y} of helpers) {
        const to = source.getClientRects().length
          ? source.getBoundingClientRect()
          : null;

        if (reducedMotion || !to) {
          helper.remove();
          continue;
        }

        helper
          .animate(
            [
              {transform: `translate(${x}px, ${y}px)`},
              {transform: `translate(${to.left}px, ${to.top}px)`},
            ],
            {duration: RETURN_DURATION, easing: 'ease-out'}
          )
          .finished.finally(() => helper.remove());
      }
    });
  };

  // Pragmatic's pointer position, and its end to the drag, which covers a
  // drop, a cancel, and a source that went away. A monitor added during a
  // drag gets the rest of it.
  const stopMonitoring = monitorForElements({
    onDrag: ({location}) => {
      pointerX = location.current.input.clientX;
      pointerY = location.current.input.clientY;
    },
    onDrop: stop,
  });
  place();
  frame = requestAnimationFrame(tick);
}

/**
 * Sets a drag's preview to `element`, held where it was picked up. Call it
 * from a pragmatic draggable's `onGenerateDragPreview`.
 *
 * By default the preview is a copy drawn toward the slot the item would land
 * in, as Garnish's sorts drew theirs. Pass `magnetic: false` for a drag that
 * drops onto targets rather than into a slot, such as moving assets into a
 * folder, to use the browser's drag image instead. Pass the other items a
 * magnetic drag carries, such as the rest of a selection, as `stack`, and an
 * `opacity` below 1 to let the list show through its copies, as Garnish's
 * `helperOpacity` did.
 */
export function setDragPreview(
  element: HTMLElement,
  nativeSetDragImage: DataTransfer['setDragImage'] | null,
  input: Input,
  {
    magnetic = true,
    stack,
    opacity,
  }: {magnetic?: boolean; stack?: HTMLElement[]; opacity?: number} = {}
): void {
  if (magnetic) {
    disableNativeDragPreview({nativeSetDragImage});
    startMagneticHelper(element, input, stack, opacity);
    return;
  }

  const rect = element.getBoundingClientRect();
  // The element itself, as it's drawn, held where it was picked up. A
  // clone would lose its web components' properties and the content
  // they render for themselves (a color select's swatch, say).
  if (!(element instanceof HTMLTableRowElement)) {
    // Its own compositing layer while the browser captures it. Without
    // one, inside a scrolling container (such as a popover's), Chrome
    // takes in what's around it and positions it from the container's
    // top rather than its own.
    const willChange = element.style.willChange;
    element.style.willChange = 'transform';
    nativeSetDragImage?.(
      element,
      input.clientX - rect.left,
      input.clientY - rect.top
    );
    requestAnimationFrame(() => {
      element.style.willChange = willChange;
    });

    return;
  }

  // A table row is drawn in a table of its own, its cells as wide as
  // they are in place.
  setCustomNativeDragPreview({
    getOffset: preserveOffsetOnSource({
      element,
      input,
    }),
    render({container}) {
      // Clone the element for the drag preview (must be synchronous)
      const preview = cloneForDragPreview(element);
      preview.style.width = `${rect.width}px`;
      preview.style.height = `${rect.height}px`;
      const sourceTable = element.closest('table')!;
      const table = sourceTable.cloneNode(false) as HTMLTableElement;
      table.style.width = `${sourceTable.getBoundingClientRect().width}px`;
      table.style.tableLayout = 'fixed';

      [...preview.children].forEach((cell, index) => {
        const sourceCell = element.cells[index]!;
        const previewCell = cell as HTMLElement;
        previewCell.style.boxSizing = 'border-box';
        previewCell.style.width = `${sourceCell.getBoundingClientRect().width}px`;
      });

      table.createTBody().appendChild(preview);
      container.appendChild(table);

      return () => preview.remove();
    },
    nativeSetDragImage,
  });
}
