import {combine} from '@atlaskit/pragmatic-drag-and-drop/combine';
import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/element/adapter';
import {
  attachClosestEdge,
  extractClosestEdge,
} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge';
import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {ReorderSession} from '@craftcms/ui/utilities/reorder-session';
import {announce} from '@/common/announcer';

export interface SortableListOptions {
  /** The element that holds the items. */
  list: HTMLElement;
  /** The items, in order. Read whenever they're registered or moved. */
  getItems: () => HTMLElement[];
  /** Matches the element within an item that starts a drag. */
  handle: string;
  /**
   * `vertical` stacks the items, and `horizontal` puts them in a row that may
   * wrap, reading left to right (right to left in RTL).
   */
  orientation?: 'vertical' | 'horizontal';
  /**
   * The items a drag of `item` carries, in list order, such as a selection
   * it's part of. Defaults to the item alone.
   */
  getDraggees?: (item: HTMLElement) => HTMLElement[];
  /** The item's name, for keyboard move announcements. */
  getLabel?: (item: HTMLElement) => string;
  /**
   * Splits the items into several lists, such as groups, that items can be
   * dragged between. `getItems` returns them all in document order, with an
   * end item last in each list: an empty item that can't be dragged, so items
   * can still land at the end of a list, even an empty one. Items land before
   * an end item, never after it.
   */
  lists?: {
    isEnd: (item: HTMLElement) => boolean;
    /** The name of the list an end item closes, for keyboard moves. */
    getLabel: (end: HTMLElement) => string;
  };
  /** Called once items have moved to a new place in the list. */
  onSort: () => void;
}

type Data = Record<string | symbol, unknown>;

/** Where the dragged items would go: next to `target`, before or after it. */
interface Placement {
  target: HTMLElement;
  before: boolean;
}

/**
 * Drag reordering for a list rendered outside Vue, such as a server-rendered
 * one, with pragmatic drag-and-drop and the same look as `DragList`'s shadow
 * mode: the dragged items leave their slots, and a placeholder the size of
 * the grabbed one (`cp-drag-shadow`) takes the slot they would land in.
 *
 * Call {@link refresh} whenever items are added or removed. An item's
 * `craft-reorder-button` can start a keyboard move with
 * {@link startKeyboardMove}.
 */
export class SortableList {
  readonly #options: SortableListOptions;
  readonly #instance = Symbol('sortable-list');
  #itemCleanups: Array<() => void> = [];
  readonly #monitorCleanup: () => void;
  #shadow: HTMLElement | null = null;
  #draggees: HTMLElement[] = [];
  #session: ReorderSession | null = null;

  constructor(options: SortableListOptions) {
    this.#options = options;
    this.#monitorCleanup = monitorForElements({
      canMonitor: ({source}) => source.data.instance === this.#instance,
      onDragStart: ({source}) => this.#lift(source.data.item as HTMLElement),
      // `onDrag` too, since crossing to the item's other edge doesn't change
      // the drop target.
      onDropTargetChange: ({location}) =>
        this.#placeShadow(this.#placementFor(location.current.dropTargets[0])),
      onDrag: ({location}) =>
        this.#placeShadow(this.#placementFor(location.current.dropTargets[0])),
      onDrop: ({location}) => {
        // Read from where it was let go. A cancelled drag (Escape, say) ends
        // over no target.
        const placement = this.#placementFor(location.current.dropTargets[0]);
        const draggees = this.#draggees;
        this.#reset();

        if (placement) {
          this.#move(draggees, placement);
        }
      },
    });
    this.refresh();
  }

  /** Registers the current items. */
  refresh(): void {
    this.#itemCleanups.forEach((cleanup) => cleanup());
    this.#itemCleanups = this.#options
      .getItems()
      .map((item) => this.#register(item));
  }

  destroy(): void {
    this.#session?.cancel();
    this.#itemCleanups.forEach((cleanup) => cleanup());
    this.#itemCleanups = [];
    this.#monitorCleanup();
    this.#reset();
  }

  /**
   * Moves `item` from the keyboard, from its reorder button's Move action
   * (`craft-reorder-start`). The item stays in place, faded, so its button
   * keeps focus, and the shadow shows where it would land.
   */
  startKeyboardMove(item: HTMLElement, button: CraftReorderButton): void {
    this.#session?.cancel();

    const items = this.#options.getItems();
    const from = items.indexOf(item);

    if (from === -1) {
      return;
    }

    item.classList.add('cp-drag-source');
    const {lists} = this.#options;
    this.#session = new ReorderSession({
      button,
      from,
      count: items.length,
      label: this.#options.getLabel?.(item) ?? item.innerText.trim(),
      // Past the last end item is outside every list.
      canLand: lists ? (gap) => gap < items.length : undefined,
      positionAt: lists
        ? (gap) => this.#positionInList(items, item, gap)
        : undefined,
      announce: (message) => announce(message),
      onPreview: (gap) =>
        this.#placeShadow(gap === null ? null : this.#gapPlacement(gap), item),
      onCommit: (gap) => this.#move([item], this.#gapPlacement(gap)),
      onEnd: () => {
        item.classList.remove('cp-drag-source');
        this.#removeShadow();
        this.#session = null;
      },
    });
    this.#session.start();
  }

  /**
   * Where gap `gap` puts `item` when the items span several lists: its
   * position within the list the gap is in, counting `item` there.
   */
  #positionInList(
    items: HTMLElement[],
    item: HTMLElement,
    gap: number
  ): {position: number; count: number; list: string} {
    const isEnd = this.#options.lists!.isEnd;
    let start = gap;
    while (start > 0 && !isEnd(items[start - 1]!)) {
      start--;
    }
    let end = gap;
    while (!isEnd(items[end]!)) {
      end++;
    }

    const others = (from: number, to: number) =>
      items.slice(from, to).filter((other) => other !== item).length;

    return {
      position: others(start, gap) + 1,
      count: others(start, end) + 1,
      list: this.#options.lists!.getLabel(items[end]!),
    };
  }

  #register(item: HTMLElement): () => void {
    if (this.#options.lists?.isEnd(item)) {
      return dropTargetForElements({
        element: item,
        canDrop: ({source}) => source.data.instance === this.#instance,
        getIsSticky: () => true,
        getData: () => ({item, end: true}),
      });
    }

    const handle = item.querySelector<HTMLElement>(this.#options.handle);

    if (!handle) {
      return () => {};
    }

    return combine(
      draggable({
        element: handle,
        getInitialData: () => ({instance: this.#instance, item}),
        onGenerateDragPreview: ({nativeSetDragImage, location}) => {
          // The item as it's drawn, held where it was picked up. Its own
          // compositing layer keeps Chrome from taking in what's around it.
          const rect = item.getBoundingClientRect();
          const willChange = item.style.willChange;
          item.style.willChange = 'transform';
          nativeSetDragImage?.(
            item,
            location.current.input.clientX - rect.left,
            location.current.input.clientY - rect.top
          );
          requestAnimationFrame(() => {
            item.style.willChange = willChange;
          });
        },
        onDrop: () => {
          // A drag swallows the handle's `pointerup`, which can leave it
          // stuck in `:hover` until pointer events are briefly turned off.
          handle.style.pointerEvents = 'none';
          requestAnimationFrame(() => {
            handle.style.pointerEvents = '';
          });
        },
      }),
      dropTargetForElements({
        element: item,
        canDrop: ({source}) => source.data.instance === this.#instance,
        // Keeps the shadow where it was while the pointer crosses a gap.
        getIsSticky: () => true,
        getData: ({input}) =>
          attachClosestEdge(
            {item},
            {
              element: item,
              input,
              allowedEdges:
                this.#options.orientation === 'horizontal'
                  ? ['left', 'right']
                  : ['top', 'bottom'],
            }
          ),
      })
    );
  }

  /**
   * Takes the dragged items out of the list, once the browser has its
   * picture of the grabbed one, and puts the shadow in its slot.
   */
  #lift(item: HTMLElement): void {
    this.#draggees = this.#options.getDraggees?.(item) ?? [item];
    this.#placeShadow({target: item, before: true}, item);
    this.#draggees.forEach((draggee) =>
      draggee.classList.add('cp-drag-lifted')
    );
  }

  #placementFor(
    target: {data: Data; element: Element} | undefined
  ): Placement | null {
    const item = target?.data.item;

    if (target?.data.end && item instanceof HTMLElement) {
      return {target: item, before: true};
    }

    const edge = target ? extractClosestEdge(target.data) : null;

    if (!(item instanceof HTMLElement) || !edge) {
      return null;
    }

    return {target: item, before: this.#isStart(edge, item)};
  }

  /** Whether an edge is the item's start: an RTL row starts on the right. */
  #isStart(edge: Edge, item: HTMLElement): boolean {
    if (edge === 'top' || edge === 'bottom') {
      return edge === 'top';
    }

    return (edge === 'left') !== (getComputedStyle(item).direction === 'rtl');
  }

  /** The placement for a gap, counted from 0 (before the first item). */
  #gapPlacement(gap: number): Placement {
    const items = this.#options.getItems();

    return gap < items.length
      ? {target: items[gap]!, before: true}
      : {target: items[items.length - 1]!, before: false};
  }

  /**
   * Puts the shadow at `placement`, sized like `item` (the grabbed one).
   * Without a placement it stays where it is.
   */
  #placeShadow(placement: Placement | null, item?: HTMLElement): void {
    if (!placement) {
      if (this.#session) {
        this.#removeShadow();
      }
      return;
    }

    if (!this.#shadow && item) {
      const rect = item.getBoundingClientRect();
      this.#shadow = document.createElement(item.localName);
      this.#shadow.className = 'cp-drag-shadow';
      this.#shadow.setAttribute('aria-hidden', 'true');
      this.#shadow.style.inlineSize = `${rect.width}px`;
      this.#shadow.style.blockSize = `${rect.height}px`;
    }

    if (!this.#shadow) {
      return;
    }

    const sibling = placement.before
      ? placement.target.previousElementSibling
      : placement.target.nextElementSibling;
    if (sibling === this.#shadow) {
      return;
    }

    if (placement.before) {
      placement.target.before(this.#shadow);
    } else {
      placement.target.after(this.#shadow);
    }
  }

  #removeShadow(): void {
    this.#shadow?.remove();
    this.#shadow = null;
  }

  /** Moves `items` to `placement`, and reports it if the order changed. */
  #move(items: HTMLElement[], placement: Placement): void {
    if (items.includes(placement.target)) {
      return;
    }

    const before = this.#options.getItems();

    if (placement.before) {
      placement.target.before(...items);
    } else {
      placement.target.after(...items);
    }

    const after = this.#options.getItems();

    if (after.some((item, index) => item !== before[index])) {
      this.#options.onSort();
    }
  }

  #reset(): void {
    this.#draggees.forEach((draggee) =>
      draggee.classList.remove('cp-drag-lifted')
    );
    this.#draggees = [];
    this.#removeShadow();
  }
}
