import type {ReactiveController, ReactiveControllerHost} from 'lit';
import {combine} from '@atlaskit/pragmatic-drag-and-drop/utils/combine';
import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import type {ElementDragPayload} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import {attachClosestEdge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge/attach-closest-edge';
import {extractClosestEdge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge/extract-closest-edge';

export interface ReorderableItem {
  /** The element that moves, and that items are dropped beside. */
  element: HTMLElement;
  /** Where a drag starts. Defaults to the whole element. */
  handle?: HTMLElement | null;
}

export interface ReorderableControllerOptions {
  /** Called when an item is dropped somewhere new. */
  onReorder: (startIndex: number, finishIndex: number) => void;
}

type Data = Record<string | symbol, unknown>;

/**
 * Whether `node` is inside `ancestor` as it's rendered, counting content
 * slotted into it, such as a row's slotted label.
 */
function composedContains(ancestor: Element, node: Element): boolean {
  for (let el: Element | null = node; el;) {
    if (el === ancestor) {
      return true;
    }

    el =
      el.assignedSlot ??
      el.parentElement ??
      (el.parentNode as ShadowRoot | null)?.host ??
      null;
  }

  return false;
}

/**
 * Drag reordering for a Lit host's vertical list, with pragmatic
 * drag-and-drop, the engine the control panel's Vue lists use.
 *
 * Pragmatic can't see elements inside a shadow root: the browser retargets
 * `dragstart` and every drag event to the host. So the host itself is the one
 * draggable and drop target, and the controller works out which item is under
 * the pointer with the shadow root's `elementFromPoint()`. The host is only
 * draggable while one of the items' handles is pressed, so text inside it
 * stays selectable.
 *
 * The host hands over its items with {@link setItems} after each render, and
 * reads {@link draggingIndex} and {@link dropIndex} to draw them.
 */
export class ReorderableController implements ReactiveController {
  /** The index of the item being dragged, if any. */
  draggingIndex: number | null = null;

  /**
   * The gap the dragged item would land in, from 0 (before the first item) to
   * the item count (after the last), or null when it would stay put.
   */
  dropIndex: number | null = null;

  readonly #host: ReactiveControllerHost & HTMLElement;
  readonly #options: ReorderableControllerOptions;
  readonly #instance = Symbol('reorderable');
  #items: ReorderableItem[] = [];
  #cleanup: (() => void) | null = null;
  #draggableCleanup: (() => void) | null = null;
  #pressedIndex: number | null = null;

  constructor(
    host: ReactiveControllerHost & HTMLElement,
    options: ReorderableControllerOptions
  ) {
    this.#host = host;
    this.#options = options;
    host.addController(this);
  }

  hostConnected(): void {
    this.#host.addEventListener('pointerdown', this.#onPointerDown, true);

    this.#cleanup = combine(
      dropTargetForElements({
        element: this.#host,
        canDrop: ({source}) => this.#isOwn(source),
        getIsSticky: () => true,
        getData: ({input}) => {
          const index = this.#indexAt(input.clientX, input.clientY);

          return index === null
            ? {}
            : attachClosestEdge(
                {index},
                {
                  element: this.#items[index]!.element,
                  input,
                  allowedEdges: ['top', 'bottom'],
                }
              );
        },
      }),
      monitorForElements({
        canMonitor: ({source}) => this.#isOwn(source),
        onDropTargetChange: ({location}) =>
          this.#setDropIndex(location.current.dropTargets[0]?.data),
        onDrag: ({location}) =>
          this.#setDropIndex(location.current.dropTargets[0]?.data),
        onDrop: ({location}) => {
          const start = this.draggingIndex;
          // Read from where it was let go, which `onDrag` may not have caught
          // up with. A cancelled drag (Escape, say) ends over no target.
          const gap = this.#gapFor(location.current.dropTargets[0]?.data);
          this.#reset();

          if (start !== null && gap !== null) {
            this.#options.onReorder(start, gap > start ? gap - 1 : gap);
          }
        },
      })
    );
  }

  hostDisconnected(): void {
    this.#host.removeEventListener('pointerdown', this.#onPointerDown, true);
    window.removeEventListener('pointerup', this.#onPointerUp);
    this.#cleanup?.();
    this.#cleanup = null;
    this.#reset();
  }

  /** Registers the items that can be dragged, in order. Pass `[]` to stop. */
  setItems(items: ReorderableItem[]): void {
    this.#items = items;
  }

  #isOwn(source: ElementDragPayload): boolean {
    return source.data.instance === this.#instance;
  }

  /**
   * A press on an item's handle makes the host draggable until it's let go or
   * the drag ends.
   */
  #onPointerDown = (event: PointerEvent): void => {
    if (event.button !== 0 || this.draggingIndex !== null) {
      return;
    }

    const path = event.composedPath();
    const index = this.#items.findIndex(({element, handle}) =>
      path.includes(handle ?? element)
    );
    const item = this.#items[index];

    if (!item || (item.handle ?? item.element).matches('[disabled]')) {
      return;
    }

    this.#pressedIndex = index;
    this.#draggableCleanup?.();
    this.#draggableCleanup = draggable({
      element: this.#host,
      getInitialData: () => ({instance: this.#instance, index}),
      onGenerateDragPreview: ({nativeSetDragImage, location}) => {
        // The item as it's drawn, held where it was picked up, rather than
        // the whole host.
        const rect = item.element.getBoundingClientRect();
        nativeSetDragImage?.(
          item.element,
          location.current.input.clientX - rect.left,
          location.current.input.clientY - rect.top
        );
      },
      onDragStart: () => {
        this.draggingIndex = this.#pressedIndex;
        this.#host.requestUpdate();
      },
    });
    window.addEventListener('pointerup', this.#onPointerUp);
  };

  /** Let go without dragging. A drag swallows `pointerup`, and ends in `onDrop`. */
  #onPointerUp = (): void => {
    if (this.draggingIndex === null) {
      this.#reset();
    }
  };

  /**
   * The index of the item under the given point, or over a gap or the host's
   * padding, the one nearest it. Null when there are no items.
   */
  #indexAt(x: number, y: number): number | null {
    const root = this.#host.shadowRoot ?? document;
    // Past the element pragmatic keeps under the pointer while it drags.
    const hit = root
      .elementsFromPoint(x, y)
      .find((el) => !el.hasAttribute('data-pdnd-honey-pot'));
    const index = this.#items.findIndex(
      ({element}) => !!hit && composedContains(element, hit)
    );

    if (index !== -1) {
      return index;
    }

    let nearest: number | null = null;
    let nearestDistance = Infinity;

    this.#items.forEach(({element}, i) => {
      const rect = element.getBoundingClientRect();
      const distance = Math.max(rect.top - y, y - rect.bottom, 0);

      if (distance < nearestDistance) {
        nearest = i;
        nearestDistance = distance;
      }
    });

    return nearest;
  }

  /**
   * The gap a drop target's data points to. A gap that would leave the
   * dragged item where it is counts as none.
   */
  #gapFor(data: Data | undefined): number | null {
    const start = this.draggingIndex;
    const edge = data ? extractClosestEdge(data) : null;

    if (start === null || !edge || typeof data?.index !== 'number') {
      return null;
    }

    const gap = edge === 'bottom' ? data.index + 1 : data.index;

    return gap === start || gap === start + 1 ? null : gap;
  }

  #setDropIndex(data: Data | undefined): void {
    const gap = this.#gapFor(data);

    if (gap !== this.dropIndex) {
      this.dropIndex = gap;
      this.#host.requestUpdate();
    }
  }

  #reset(): void {
    window.removeEventListener('pointerup', this.#onPointerUp);
    this.#draggableCleanup?.();
    this.#draggableCleanup = null;
    this.#pressedIndex = null;

    if (this.draggingIndex !== null || this.dropIndex !== null) {
      this.draggingIndex = null;
      this.dropIndex = null;
      this.#host.requestUpdate();
    }
  }
}
