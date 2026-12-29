import {combine} from '@atlaskit/pragmatic-drag-and-drop/utils/combine';
import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import type {DragLocationHistory} from '@atlaskit/pragmatic-drag-and-drop/types';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {ReorderSession} from '@craftcms/ui/utilities/reorder-session';
import {announce} from '@/common/announcer';
import {closestSlot} from '@/common/utils/closest-slot';
import {DropLine} from '@/common/utils/drop-line';
import {setDragPreview} from '@/common/utils/drag-preview';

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
   * `line` leaves the dragged items in place, faded, and draws a line where
   * they would land. `shadow` takes them out of the list and puts a
   * placeholder the size of the grabbed one in that slot instead.
   */
  indicator?: 'line' | 'shadow';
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

/** The index of the end item that closes the list gap `gap` is in. */
export function listEnd<T>(
  items: T[],
  gap: number,
  isEnd: (item: T) => boolean
): number {
  let end = gap;
  while (!isEnd(items[end]!)) {
    end++;
  }
  return end;
}

/**
 * Where gap `gap` puts `item` in items split into several lists, each closed
 * by an end item: its position within the list the gap is in, and how many
 * positions that list has, counting `item` there.
 */
export function listPosition<T>(
  items: T[],
  item: T,
  gap: number,
  isEnd: (item: T) => boolean
): {position: number; count: number} {
  let start = gap;
  while (start > 0 && !isEnd(items[start - 1]!)) {
    start--;
  }
  const end = listEnd(items, gap, isEnd);
  const others = (from: number, to: number) =>
    items.slice(from, to).filter((other) => other !== item).length;

  return {position: others(start, gap) + 1, count: others(start, end) + 1};
}

/** Where the dragged items would go: next to `target`, before or after it. */
interface Placement {
  target: HTMLElement;
  before: boolean;
}

/**
 * Drag reordering for a list rendered outside Vue, such as a server-rendered
 * one, with pragmatic drag-and-drop and the same look as `DragList`: by
 * default the dragged items stay in place, faded, and a line (`DropLine`)
 * shows where they would land. In shadow mode they leave their slots, and a
 * placeholder the size of the grabbed one (`cp-drag-shadow`) takes the slot
 * they would land in.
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
  readonly #line = new DropLine();
  #shadow: HTMLElement | null = null;
  #draggees: HTMLElement[] = [];
  #session: ReorderSession | null = null;

  constructor(options: SortableListOptions) {
    this.#options = options;
    this.#monitorCleanup = monitorForElements({
      canMonitor: ({source}) => source.data.instance === this.#instance,
      onDragStart: ({source}) => this.#lift(source.data.item as HTMLElement),
      // `onDrag` too, since the slot follows the pointer within a target.
      onDropTargetChange: ({location}) =>
        this.#showPlacement(this.#placementFor(location)),
      onDrag: ({location}) => this.#showPlacement(this.#placementFor(location)),
      onDrop: ({location}) => {
        // Read from where it was let go. A cancelled drag (Escape, say) ends
        // over no target.
        const placement = this.#placementFor(location);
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
   * keeps focus, and the line or shadow shows where it would land.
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
        ? (gap) => ({
            ...listPosition(items, item, gap, lists.isEnd),
            list: lists.getLabel(items[listEnd(items, gap, lists.isEnd)]!),
          })
        : undefined,
      announce: (message) => announce(message),
      onPreview: (gap) =>
        this.#showPlacement(
          gap === null ? null : this.#gapPlacement(gap),
          item
        ),
      onCommit: (gap) => this.#move([item], this.#gapPlacement(gap)),
      onEnd: () => {
        item.classList.remove('cp-drag-source');
        this.#line.hide();
        this.#removeShadow();
        this.#session = null;
      },
    });
    this.#session.start();
  }

  #register(item: HTMLElement): () => void {
    if (this.#options.lists?.isEnd(item)) {
      return dropTargetForElements({
        element: item,
        canDrop: ({source}) => source.data.instance === this.#instance,
        getIsSticky: () => true,
        getData: () => ({item}),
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
        onGenerateDragPreview: ({nativeSetDragImage, location}) =>
          setDragPreview(item, nativeSetDragImage, location.current.input, {
            stack: this.#options.getDraggees?.(item),
          }),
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
        // Keeps the drag in the list while the pointer leaves the items, so
        // a drop anywhere near them lands in the closest slot.
        getIsSticky: () => true,
        getData: () => ({item}),
      })
    );
  }

  /**
   * Fades the dragged items, which stay where they are while they're
   * dragged. In shadow mode, takes them out of the list instead, once the
   * browser has its picture of the grabbed one, and puts the shadow in its
   * slot.
   */
  #lift(item: HTMLElement): void {
    this.#draggees = this.#options.getDraggees?.(item) ?? [item];

    if (this.#options.indicator === 'shadow') {
      this.#placeShadow({target: item, before: true}, item);
    }

    this.#draggees.forEach((draggee) =>
      draggee.classList.add(
        this.#options.indicator === 'shadow'
          ? 'cp-drag-lifted'
          : 'cp-drag-source'
      )
    );
  }

  /**
   * Where the dragged items would land: beside the item closest to the
   * pointer, while the drag is over the list. Never after an end item, and
   * nowhere over a dragged item itself.
   */
  #placementFor(location: DragLocationHistory): Placement | null {
    if (!location.current.dropTargets[0]?.data.item) {
      return null;
    }

    const items = this.#options.getItems();
    const slot = closestSlot(
      items,
      location.current.input,
      this.#options.orientation ?? 'vertical'
    );

    if (!slot) {
      return null;
    }

    const target = items[slot.index]!;

    if (this.#draggees.includes(target)) {
      return null;
    }

    return {
      target,
      before: !slot.after || !!this.#options.lists?.isEnd(target),
    };
  }

  /** The placement for a gap, counted from 0 (before the first item). */
  #gapPlacement(gap: number): Placement {
    const items = this.#options.getItems();

    return gap < items.length
      ? {target: items[gap]!, before: true}
      : {target: items[items.length - 1]!, before: false};
  }

  /** Shows where the dragged items would land, as a shadow or a line. */
  #showPlacement(placement: Placement | null, item?: HTMLElement): void {
    if (this.#options.indicator === 'shadow') {
      this.#placeShadow(placement, item);
    } else {
      this.#showLine(placement);
    }
  }

  /**
   * Puts the shadow at `placement`, sized like `item` (the grabbed one).
   * Without a placement, a drag's shadow stays where it is, and a keyboard
   * move's goes away.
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

  /**
   * Draws the line at `placement`, unless the dragged items would land where
   * they are. Before an end item, it's after the item before that, in the
   * same list, or the list itself when it's empty.
   */
  #showLine(placement: Placement | null): void {
    const draggees = this.#session ? [] : this.#draggees;

    if (!placement || this.#isUnmoved(placement, draggees)) {
      this.#line.hide();
      return;
    }

    const {target, before} = placement;
    const axis = this.#options.orientation ?? 'vertical';

    if (this.#options.lists?.isEnd(target)) {
      const items = this.#options.getItems();
      const previous = items[items.indexOf(target) - 1];

      if (previous && !this.#options.lists.isEnd(previous)) {
        this.#line.show(previous, false, axis);
      } else {
        this.#line.showInto(target.parentElement ?? target);
      }
      return;
    }

    this.#line.show(target, before, axis);
  }

  /**
   * Whether moving the dragged items to `placement` leaves the order as it
   * is. A keyboard move's item is checked by its session, which offers no
   * such gap.
   */
  #isUnmoved(placement: Placement, draggees: HTMLElement[]): boolean {
    if (!draggees.length) {
      return false;
    }

    const items = this.#options.getItems();
    const rest = items.filter((item) => !draggees.includes(item));
    const at = rest.indexOf(placement.target) + (placement.before ? 0 : 1);
    const moved = [...rest.slice(0, at), ...draggees, ...rest.slice(at)];

    return moved.every((item, index) => item === items[index]);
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
      draggee.classList.remove('cp-drag-source', 'cp-drag-lifted')
    );
    this.#draggees = [];
    this.#line.hide();
    this.#removeShadow();
  }
}
