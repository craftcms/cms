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
import {DropLine} from '@/common/utils/drop-line';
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
 * pragmatic drag-and-drop and the drop line other lists use: the tab stays
 * in place, faded, and a line (`DropLine`) shows where it would land. Content
 * tabs wrap into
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
  /** Where the tab would land now, if anywhere. */
  #placement: Placement | null = null;
  readonly #line = new DropLine();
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
    const tabs = this.#designer.tabElements();
    tabs.forEach((tab, index) => {
      const button = tab.querySelector(
        ':scope > .tabs > .tab > craft-reorder-button'
      );
      button?.setAttribute(
        'position',
        tabs.length === 1
          ? 'only'
          : index === 0
            ? 'first'
            : index === tabs.length - 1
              ? 'last'
              : 'middle'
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
   * stays in place, faded, so its button keeps focus, and the line shows
   * where it would land.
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
      onPreview: (gap) =>
        this.#place(
          gap === null
            ? null
            : this.#isColumn(items[gap]!)
              ? {target: items[gap]!, before: false}
              : {target: items[gap]!, before: true}
        ),
      onCommit: (gap) =>
        this.#settle(tab, (el) => this.#insertAt(items[gap]!, el)),
      onEnd: () => {
        tab.classList.remove('cp-drag-source');
        this.#place(null);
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
          setDragPreview(tab, nativeSetDragImage, location.current.input),
      }),
      dropTargetForElements({
        element: tab,
        canDrop: this.#canDrop,
        // Keeps the line where it was while the pointer crosses a gap.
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

  #registerColumn(column: HTMLElement): () => void {
    return dropTargetForElements({
      element: column,
      canDrop: this.#canDrop,
      getData: () => ({column}),
    });
  }

  /** Fades the dragged tab, which stays where it is while it's dragged. */
  #lift(tab: HTMLElement): void {
    this.#source = tab;
    document.body.classList.add('dragging');
    tab.classList.add('cp-drag-source');
  }

  #follow(location: DragLocationHistory): void {
    const placement = this.#placementFor(location);
    if (placement) {
      this.#place(placement);
    }
  }

  /**
   * Where the tab would land: beside the tab under the pointer, or at the end
   * of the column under it. Null outside the columns, and between the tabs of
   * the column the tab, or its line, is already in, which leaves the line
   * where it was.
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
        const current = this.#placement?.target;
        return this.#source?.parentElement === column ||
          current === column ||
          current?.parentElement === column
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
   * Keeps `placement` as where the tab would land, and draws its line, unless
   * it would land where it is. After a column, it's after the column's last
   * tab, or the column is marked when it has none.
   */
  #place(placement: Placement | null): void {
    const source = this.#source;

    if (placement && source) {
      const {target, before} = placement;
      const unmoved = this.#isColumn(target)
        ? target.lastElementChild === source
        : target === source ||
          (before
            ? target.previousElementSibling === source
            : target.nextElementSibling === source);

      if (unmoved) {
        placement = null;
      }
    }

    this.#placement = placement;

    if (!placement) {
      this.#line.hide();
      return;
    }

    let {target, before} = placement;

    if (this.#isColumn(target)) {
      const last = [
        ...target.querySelectorAll<HTMLElement>(':scope > .fld-tab'),
      ]
        .filter((tab) => tab !== source)
        .at(-1);

      if (!last) {
        this.#line.showInto(target);
        return;
      }

      target = last;
      before = false;
    }

    this.#line.show(
      target,
      before,
      this.#isSidebarColumn(target.parentElement) ? 'vertical' : 'horizontal'
    );
  }

  #drop(location: DragLocationHistory): void {
    const tab = this.#source;
    const placement = this.#placement;
    this.#reset();
    // Escape, or letting go outside the designer, ends over no target.
    if (!tab || !placement || location.current.dropTargets.length === 0) {
      return;
    }

    const {target, before} = placement;
    this.#settle(tab, (el) =>
      this.#isColumn(target)
        ? target.append(el)
        : before
          ? target.before(el)
          : target.after(el)
    );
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

  #reset(): void {
    this.#source?.classList.remove('cp-drag-source');
    this.#source = null;
    this.#place(null);
    document.body.classList.remove('dragging');
  }
}
