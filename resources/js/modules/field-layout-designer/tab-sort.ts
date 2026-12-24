import {combine} from '@atlaskit/pragmatic-drag-and-drop/utils/combine';
import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import {attachClosestEdge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge/attach-closest-edge';
import {extractClosestEdge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge/extract-closest-edge';
import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
import type {DragLocationHistory} from '@atlaskit/pragmatic-drag-and-drop/types';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {ReorderSession} from '@craftcms/ui/utilities/reorder-session';
import {t} from '@craftcms/ui/utilities/translate';
import {announce} from '@/common/announcer';
import {setDragPreview} from '@/common/utils/drag-preview';
import {listEnd, listPosition} from '@/common/utils/sortable-list';
import {fldTabData} from './support';
import type {FieldLayoutDesigner} from './field-layout-designer';

/** Elements within a tab's label that a drag can't start from. */
const NOT_DRAGGABLE = 'craft-action-menu, craft-button, button, a[href], input';

/** Where the dragged tab would go: next to `target`, before or after it. */
interface Placement {
  target: Element;
  before: boolean;
}

/**
 * Drags tabs within and between the content and sidebar columns, with
 * pragmatic drag-and-drop and the shadow placeholder other lists use: the
 * tab leaves its slot, and a slot with a placeholder its size
 * (`cp-drag-shadow`) takes the one it would land in. Content tabs wrap into
 * rows, so they're hit-tested by their left and right edges, and sidebar
 * tabs by their top and bottom ones. A tab dropped into the other column
 * takes on its type.
 *
 * Each tab's reorder button moves it from the keyboard: Move left and right
 * (up and down in the sidebar) step into the other column past an end, and
 * Move starts a {@link ReorderSession} across both columns.
 *
 * Replaces `TabDrag` within the designer. `addItems()` and `removeItems()`
 * stay for code written against it; both re-read the tabs.
 */
export class TabSort {
  readonly #designer: FieldLayoutDesigner;
  readonly #instance = Symbol('fld-tab-sort');
  #cleanups: Array<() => void> = [];
  readonly #monitorCleanup: () => void;
  #refreshQueued = false;
  /** What the last press landed on, since `canDrag` doesn't get the event. */
  #pressed: Element | null = null;
  #slot: HTMLElement | null = null;
  #source: HTMLElement | null = null;
  #session: ReorderSession | null = null;

  constructor(designer: FieldLayoutDesigner) {
    this.#designer = designer;
    document.addEventListener('pointerdown', this.#onPointerDown, true);
    this.#monitorCleanup = monitorForElements({
      canMonitor: ({source}) => source.data.instance === this.#instance,
      onDragStart: ({source}) => this.#lift(source.data.tab as HTMLElement),
      onDropTargetChange: ({location}) => this.#follow(location),
      onDrag: ({location}) => this.#follow(location),
      onDrop: ({location}) => this.#drop(location),
    });
    this.refresh();
  }

  /** Registers the current tabs and both columns. */
  refresh(): void {
    this.#cleanups.forEach((cleanup) => cleanup());
    this.#cleanups = [
      this.#registerColumn(this.#designer.$contentTabContainer),
      this.#registerColumn(this.#designer.$sidebarTabContainer),
      ...this.#designer.tabElements().map((tab) => this.#registerTab(tab)),
    ];
    this.updatePositions();
  }

  /**
   * Sets each tab's reorder button `position`, counted across both columns,
   * and its orientation, which follows its column.
   */
  updatePositions(): void {
    // Counted with the columns' ends, as `moveBy()` steps into the other
    // column past an end, empty or not.
    const items = this.#sequence();
    this.#designer.tabElements().forEach((tab) => {
      const index = items.indexOf(tab);
      const up = index > 0;
      const down = index + 2 < items.length;
      const button = tab.querySelector(
        ':scope > .tabs > .tab > craft-reorder-button'
      );
      button?.setAttribute(
        'position',
        up && down ? 'middle' : up ? 'last' : down ? 'first' : 'only'
      );
      button?.setAttribute(
        'orientation',
        this.#isSidebarColumn(tab.parentElement) ? 'vertical' : 'horizontal'
      );
    });
  }

  /** Moves a tab back or forward a place, into the other column past an end. */
  moveBy(tab: HTMLElement, direction: -1 | 1): void {
    const items = this.#sequence();
    const from = items.indexOf(tab);
    const gap = direction === -1 ? from - 1 : from + 2;
    if (from === -1 || gap < 0 || gap >= items.length) {
      return;
    }
    this.#settle(tab, (el) => this.#insertAt(items[gap]!, el));
  }

  /**
   * Moves a tab from the keyboard, from its reorder button's Move action. It
   * stays in place, faded, so its button keeps focus, and a slot shows where
   * it would land.
   */
  startKeyboardMove(tab: HTMLElement, button: CraftReorderButton): void {
    this.#session?.cancel();

    const items = this.#sequence();
    const from = items.indexOf(tab);
    if (from === -1) {
      return;
    }

    const isEnd = (item: HTMLElement) => this.#isColumn(item);
    this.#source = tab;
    tab.classList.add('cp-drag-source');
    this.#session = new ReorderSession({
      button,
      from,
      count: items.length,
      label: fldTabData.get(tab)?.config.name ?? tab.innerText.trim(),
      // Past the sidebar column's end is outside both columns.
      canLand: (gap) => gap < items.length,
      positionAt: (gap) => ({
        ...listPosition(items, tab, gap, isEnd),
        list: this.#isSidebarColumn(items[listEnd(items, gap, isEnd)]!)
          ? t('Sidebar Tabs')
          : t('Content Tabs'),
      }),
      announce: (message) => announce(message),
      onPreview: (gap) => {
        if (gap === null) {
          this.#removeSlot();
        } else {
          this.#placeSlot({target: items[gap]!, before: true});
        }
      },
      onCommit: (gap) =>
        this.#settle(tab, (el) => this.#insertAt(items[gap]!, el)),
      onEnd: () => {
        tab.classList.remove('cp-drag-source');
        this.#removeSlot();
        this.#source = null;
        this.#session = null;
      },
    });
    this.#session.start();
  }

  /** The content tabs, then that column, then the sidebar tabs and column. */
  #sequence(): HTMLElement[] {
    const {$contentTabContainer: content, $sidebarTabContainer: sidebar} =
      this.#designer;
    const tabs = (column: HTMLElement) =>
      Array.from(column.querySelectorAll<HTMLElement>(':scope > .fld-tab'));
    return [...tabs(content), content, ...tabs(sidebar), sidebar];
  }

  #isColumn(el: Element): boolean {
    return (
      el === this.#designer.$contentTabContainer ||
      el === this.#designer.$sidebarTabContainer
    );
  }

  /** Puts `el` before `item`, or at the end of it if it's a column. */
  #insertAt(item: HTMLElement, el: HTMLElement): void {
    if (this.#isColumn(item)) {
      item.append(el);
    } else {
      item.before(el);
    }
  }

  /** Kept for code written against `TabDrag`. */
  addItems(..._items: unknown[]): void {
    this.#queueRefresh();
  }

  /** Kept for code written against `TabDrag`. */
  removeItems(..._items: unknown[]): void {
    this.#queueRefresh();
  }

  destroy(): void {
    this.#session?.cancel();
    document.removeEventListener('pointerdown', this.#onPointerDown, true);
    this.#cleanups.forEach((cleanup) => cleanup());
    this.#cleanups = [];
    this.#monitorCleanup();
    this.#reset();
  }

  #queueRefresh(): void {
    if (this.#refreshQueued) {
      return;
    }
    this.#refreshQueued = true;
    queueMicrotask(() => {
      this.#refreshQueued = false;
      this.refresh();
    });
  }

  #onPointerDown = (ev: PointerEvent): void => {
    this.#pressed = ev.target instanceof Element ? ev.target : null;
  };

  #canDrop = ({source}: {source: {data: Record<string | symbol, unknown>}}) =>
    source.data.instance === this.#instance;

  #isSidebarColumn(column: Element | null): boolean {
    return column === this.#designer.$sidebarTabContainer;
  }

  #registerTab(tab: HTMLElement): () => void {
    const label = tab.querySelector<HTMLElement>(':scope > .tabs > .tab');
    if (!label) {
      return () => {};
    }

    return combine(
      draggable({
        element: label,
        canDrag: () => !this.#pressed?.closest(NOT_DRAGGABLE),
        getInitialData: () => ({instance: this.#instance, tab}),
        onGenerateDragPreview: ({nativeSetDragImage, location}) =>
          // As in Craft 5, the copy isn't pulled toward the shadow, and it
          // trails the pointer by Garnish's default `helperLagBase`.
          setDragPreview(tab, nativeSetDragImage, location.current.input, {
            magnetStrength: 1,
            helperLag: 3,
          }),
      }),
      dropTargetForElements({
        element: tab,
        canDrop: this.#canDrop,
        // Keeps the slot where it was while the pointer crosses a gap.
        getIsSticky: () => true,
        getData: ({input}) =>
          attachClosestEdge(
            {tab},
            {
              element: tab,
              input,
              allowedEdges: this.#isSidebarColumn(tab.parentElement)
                ? ['top', 'bottom']
                : ['left', 'right'],
            }
          ),
      })
    );
  }

  /**
   * Registers the column's pane, which keeps its size when the column is
   * empty and has no height of its own, so a tab can still be dropped into it.
   */
  #registerColumn(column: HTMLElement): () => void {
    return dropTargetForElements({
      element: column.closest<HTMLElement>('.fld-pane') ?? column,
      canDrop: this.#canDrop,
      getData: () => ({column}),
    });
  }

  /**
   * Takes the tab out of its column, once the browser has its picture, and
   * puts the slot in its place.
   */
  #lift(tab: HTMLElement): void {
    this.#source = tab;
    document.body.classList.add('dragging');
    this.#placeSlot({target: tab, before: true});
    tab.classList.add('cp-drag-lifted');
  }

  #follow(location: DragLocationHistory): void {
    const placement = this.#placementFor(location);
    if (placement) {
      this.#placeSlot(placement);
    }
  }

  /**
   * Where the tab would land: beside the tab under the pointer, or in the
   * column under it, where the slot already is or at its end. Null outside
   * the columns, which leaves the slot where it was.
   */
  #placementFor(location: DragLocationHistory): Placement | null {
    for (const target of location.current.dropTargets) {
      const tab = target.data.tab;
      if (tab instanceof HTMLElement) {
        const edge = extractClosestEdge(target.data);
        return edge ? {target: tab, before: this.#isStart(edge, tab)} : null;
      }

      const column = target.data.column;
      if (column instanceof HTMLElement) {
        return this.#slot?.parentElement === column
          ? null
          : {target: column, before: false};
      }
    }

    return null;
  }

  /** Whether an edge is the tab's start: an RTL row starts on the right. */
  #isStart(edge: Edge, tab: HTMLElement): boolean {
    if (edge === 'top' || edge === 'bottom') {
      return edge === 'top';
    }

    return (edge === 'left') !== (getComputedStyle(tab).direction === 'rtl');
  }

  /**
   * Puts the slot at `placement`. It's spaced like a tab (`fld-tab-slot`),
   * and holds a placeholder as tall as the dragged tab without its spacing.
   * A placement after a column appends to it.
   */
  #placeSlot(placement: Placement): void {
    if (!this.#slot) {
      if (!this.#source) {
        return;
      }
      const style = getComputedStyle(this.#source);
      const height =
        this.#source.getBoundingClientRect().height -
        parseFloat(style.paddingBlockEnd || '0');
      this.#slot = document.createElement('div');
      this.#slot.className = 'fld-tab-slot';
      this.#slot.setAttribute('aria-hidden', 'true');
      const shadow = document.createElement('div');
      shadow.className = 'cp-drag-shadow';
      shadow.style.blockSize = `${height}px`;
      this.#slot.append(shadow);
    }

    const {target, before} = placement;
    if (this.#isColumn(target)) {
      if (target.lastElementChild !== this.#slot) {
        target.append(this.#slot);
      }
      return;
    }

    const sibling = before
      ? target.previousElementSibling
      : target.nextElementSibling;
    if (sibling === this.#slot) {
      return;
    }

    if (before) {
      target.before(this.#slot);
    } else {
      target.after(this.#slot);
    }
  }

  #drop(location: DragLocationHistory): void {
    // Escape, or letting go outside the designer, ends over no target.
    if (location.current.dropTargets.length) {
      // From where it was let go, which `onDrag` may not have caught up with.
      this.#follow(location);
    }
    const tab = this.#source;
    const slot = this.#slot;
    if (!tab || !slot || location.current.dropTargets.length === 0) {
      this.#reset();
      return;
    }

    this.#settle(tab, (el) => slot.replaceWith(el));
    this.#reset();
  }

  /**
   * Puts `tab` in place with `insert`, and updates the grid, the tab's type
   * and the config.
   */
  #settle(tab: HTMLElement, insert: (el: HTMLElement) => void): void {
    insert(tab);

    const grid = this.#designer.tabGrid;
    if (tab.parentElement === this.#designer.$contentTabContainer) {
      grid?.addItems(tab);
    } else {
      grid?.removeItems(tab);
    }

    const fldTab = fldTabData.get(tab);
    fldTab?.syncTypeWithColumn();
    fldTab?.updatePositionInConfig();
    this.#designer.refreshReorderPositions();
  }

  #removeSlot(): void {
    this.#slot?.remove();
    this.#slot = null;
  }

  #reset(): void {
    this.#source?.classList.remove('cp-drag-lifted');
    this.#source = null;
    this.#removeSlot();
    document.body.classList.remove('dragging');
  }
}
