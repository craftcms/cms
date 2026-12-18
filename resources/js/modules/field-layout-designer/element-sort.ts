import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import type {DragLocationHistory} from '@atlaskit/pragmatic-drag-and-drop/types';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {ReorderSession} from '@craftcms/ui/utilities/reorder-session';
import {announce} from '@/common/announcer';
import {setDragPreview} from '@/common/utils/drag-preview';
import {DropLine} from '@/common/utils/drop-line';
import {listEnd, listPosition} from '@/common/utils/sortable-list';
import {fldElementData, fldTabData} from './support';
import type {FieldLayoutDesigner} from './field-layout-designer';

/** Elements within a layout element that a drag can't start from. */
const NOT_DRAGGABLE =
  'craft-action-menu, craft-slide-picker-button, craft-button, button, a[href], input';

/** Ends each tab's elements in {@link ElementSort.#sequence}. */
const isAddButton = (item: HTMLElement) =>
  item.matches('[command="--add-field"]');

/** Where the dragged element would go: next to `target`, before or after it. */
interface Placement {
  target: Element;
  before: boolean;
}

/**
 * Drags layout elements between and within tabs, with pragmatic drag-and-drop
 * and the drop line other lists use: the dragged element stays in place,
 * faded, and a line (`DropLine`) shows where it would land.
 *
 * Each placed element's reorder button moves it from the keyboard: Move up
 * and Move down step into the neighboring tab past a tab's ends, and Move
 * starts a {@link ReorderSession} across every tab.
 *
 * Library elements drag in as copies, and stay faded in the library while
 * they're dragged. Dropping a placed element anywhere in the designer outside
 * the tabs, or on the library, takes it out of the layout, unless it's
 * mandatory. Escape, or letting go outside the designer, cancels.
 *
 * Replaces `ElementDrag` within the designer. `addItems()` and `removeItems()`
 * stay for code written against it; both re-read the elements.
 */
export class ElementSort {
  readonly #designer: FieldLayoutDesigner;
  readonly #instance = Symbol('fld-element-sort');
  #cleanups: Array<() => void> = [];
  readonly #monitorCleanup: () => void;
  #refreshQueued = false;
  /** What the last press landed on, since `canDrag` doesn't get the event. */
  #pressed: Element | null = null;
  #source: HTMLElement | null = null;
  /** Where the element would land now, if anywhere. */
  #placement: Placement | null = null;
  readonly #line = new DropLine();
  #session: ReorderSession | null = null;

  constructor(designer: FieldLayoutDesigner) {
    this.#designer = designer;
    document.addEventListener('pointerdown', this.#onPointerDown, true);
    this.#monitorCleanup = monitorForElements({
      canMonitor: ({source}) => source.data.instance === this.#instance,
      onDragStart: ({source}) => this.#lift(source.element),
      onDropTargetChange: ({location}) => this.#follow(location),
      onDrag: ({location}) => this.#follow(location),
      onDrop: ({location}) => this.#drop(location),
    });
    this.refresh();
  }

  /** Registers the current elements, tabs, and library. */
  refresh(): void {
    this.#cleanups.forEach((cleanup) => cleanup());
    this.#cleanups = [];

    const designer = this.#designer;
    if (designer.settings!.readOnly) {
      return;
    }

    for (const tab of designer.tabElements()) {
      for (const element of this.#placedElements(tab)) {
        this.#cleanups.push(this.#draggable(element));
      }
    }

    const library: HTMLElement | null = designer.$libraryContainer;
    if (library) {
      this.#cleanups.push(this.#registerRemoveArea(library));
      for (const element of library.querySelectorAll<HTMLElement>(
        '.fld-element'
      )) {
        this.#cleanups.push(this.#draggable(element));
      }
    }

    this.#cleanups.push(this.#registerRemoveArea(designer.$container));
    this.updatePositions();
  }

  /**
   * Sets each placed element's reorder button `position`, counted across
   * every tab, since Move up and Move down cross into the next tab.
   */
  updatePositions(): void {
    const elements = this.#sequence().filter((item) => !isAddButton(item));
    elements.forEach((element, index) => {
      element
        .querySelector(':scope > craft-reorder-button')
        ?.setAttribute(
          'position',
          elements.length === 1
            ? 'only'
            : index === 0
              ? 'first'
              : index === elements.length - 1
                ? 'last'
                : 'middle'
        );
    });
  }

  /** Moves a placed element up or down a place, into the next tab past an end. */
  moveBy(element: HTMLElement, direction: -1 | 1): void {
    const items = this.#sequence();
    const from = items.indexOf(element);
    const gap = direction === -1 ? from - 1 : from + 2;
    if (from === -1 || gap < 0 || gap >= items.length) {
      return;
    }
    this.#settle(element, (el) => items[gap]!.before(el));
  }

  /**
   * Moves a placed element from the keyboard, from its reorder button's Move
   * action. It stays in place, faded, so its button keeps focus, and the
   * line shows where it would land.
   */
  startKeyboardMove(element: HTMLElement, button: CraftReorderButton): void {
    this.#session?.cancel();

    const items = this.#sequence();
    const from = items.indexOf(element);
    if (from === -1) {
      return;
    }

    this.#source = element;
    element.classList.add('cp-drag-source');
    this.#session = new ReorderSession({
      button,
      from,
      count: items.length,
      label:
        fldElementData.get(element)?.getLabel() ?? element.innerText.trim(),
      // Past the last tab's Add button is outside every tab.
      canLand: (gap) => gap < items.length,
      positionAt: (gap) => ({
        ...listPosition(items, element, gap, isAddButton),
        list: this.#tabName(items[listEnd(items, gap, isAddButton)]!),
      }),
      announce: (message) => announce(message),
      onPreview: (gap) =>
        this.#place(gap === null ? null : {target: items[gap]!, before: true}),
      onCommit: (gap) => this.#settle(element, (el) => items[gap]!.before(el)),
      onEnd: () => {
        element.classList.remove('cp-drag-source');
        this.#place(null);
        this.#source = null;
        this.#session = null;
      },
    });
    this.#session.start();
  }

  /**
   * Every tab's placed elements, each tab's followed by its Add button, which
   * ends its list. Tabs without one, as in a read-only layout, are left out.
   */
  #sequence(): HTMLElement[] {
    return this.#designer.tabElements().flatMap((tab) => {
      const addBtn = tab.querySelector<HTMLElement>(
        ':scope > .fld-tabcontent > [command="--add-field"]'
      );
      return addBtn ? [...this.#placedElements(tab), addBtn] : [];
    });
  }

  #tabName(item: HTMLElement): string {
    const tab = item.closest('.fld-tab');
    return (tab ? fldTabData.get(tab)?.config.name : null) ?? '';
  }

  /** Kept for code written against `ElementDrag`. */
  addItems(..._items: unknown[]): void {
    this.#queueRefresh();
  }

  /** Kept for code written against `ElementDrag`. */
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

  /** Batches the refreshes a run of `addItems()` calls would make. */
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

  #placedElements(tab: Element): HTMLElement[] {
    return Array.from(
      tab.querySelectorAll<HTMLElement>(
        ':scope > .fld-tabcontent > .fld-element'
      )
    );
  }

  #draggable(element: HTMLElement): () => void {
    return draggable({
      element,
      canDrag: () => !this.#pressed?.closest(NOT_DRAGGABLE),
      getInitialData: () => ({instance: this.#instance}),
      onGenerateDragPreview: ({nativeSetDragImage, location}) =>
        setDragPreview(element, nativeSetDragImage, location.current.input),
    });
  }

  #canDrop = ({source}: {source: {data: Record<string | symbol, unknown>}}) =>
    source.data.instance === this.#instance;

  #registerRemoveArea(element: HTMLElement): () => void {
    return dropTargetForElements({
      element,
      canDrop: this.#canDrop,
      getData: () => ({remove: true}),
    });
  }

  #isLibraryElement(element: HTMLElement): boolean {
    return element.classList.contains('unused');
  }

  #isMandatory(element: HTMLElement): boolean {
    return element.hasAttribute('data-mandatory');
  }

  /** Fades the dragged element, which stays where it is while it's dragged. */
  #lift(element: HTMLElement): void {
    this.#source = element;
    document.body.classList.add('dragging');
    element.classList.add('cp-drag-source');
  }

  /** Moves the line to where the element would land now. */
  #follow(location: DragLocationHistory): void {
    const placement = this.#placementFor(location);

    if (placement || !this.#source || !this.#isMandatory(this.#source)) {
      // Letting go outside the tabs takes the element out, or does nothing,
      // so the line goes. A mandatory element's stays where it last was.
      this.#place(placement);
    }
  }

  /**
   * Where the element would land, as Garnish placed it: anywhere over a tab,
   * it goes before the first element whose middle is
   * below the pointer, or else at the tab's end. Null outside the tabs, or
   * over the library.
   */
  #placementFor(location: DragLocationHistory): Placement | null {
    const {dropTargets, input} = location.current;
    if (dropTargets[0]?.element !== this.#designer.$container) {
      return null;
    }

    const {clientX: x, clientY: y} = input;
    const tab = (this.#designer.tabElements() as HTMLElement[]).find((tab) => {
      const rect = tab.getBoundingClientRect();
      return (
        x >= rect.left && x <= rect.right && y >= rect.top && y <= rect.bottom
      );
    });
    const content = tab?.querySelector(':scope > .fld-tabcontent');
    if (!tab || !content) {
      return null;
    }

    const next = this.#placedElements(tab).find((element) => {
      if (element === this.#source) {
        return false;
      }
      const rect = element.getBoundingClientRect();
      return y < rect.top + rect.height / 2;
    });
    const end =
      next ?? content.querySelector(':scope > [command="--add-field"]');

    return end ? {target: end, before: true} : {target: content, before: false};
  }

  /**
   * Keeps `placement` as where the element would land, and draws its line,
   * unless it would land where it is. Before an Add button, the line is
   * after the element above it, or the tab is marked when it has none.
   */
  #place(placement: Placement | null): void {
    const source = this.#source;

    if (
      placement &&
      source &&
      !this.#isLibraryElement(source) &&
      placement.before &&
      placement.target.previousElementSibling === source
    ) {
      placement = null;
    }

    this.#placement = placement;

    if (!placement) {
      this.#line.hide();
      return;
    }

    const {target, before} = placement;
    const content = target.closest('.fld-tabcontent');

    if (target.matches('.fld-tabcontent, [command="--add-field"]')) {
      const above = [
        ...(content?.querySelectorAll(':scope > .fld-element') ?? []),
      ]
        .filter((element) => element !== source)
        .at(-1);

      if (above) {
        this.#line.show(above, false, 'vertical');
      } else {
        this.#line.showInto(content ?? target);
      }
      return;
    }

    this.#line.show(target, before, 'vertical');
  }

  #drop(location: DragLocationHistory): void {
    // From where it was let go, which `onDrag` may not have caught up with.
    // A cancelled drag ends over no target.
    if (location.current.dropTargets.length) {
      this.#follow(location);
    }
    const source = this.#source;
    const placement = this.#placement;
    // Escape, or letting go outside the designer, ends over no target.
    const cancelled = location.current.dropTargets.length === 0;
    // A mandatory element can't be taken out: it stays where it last was.
    const removing =
      !cancelled &&
      !placement &&
      !!source &&
      !this.#isMandatory(source) &&
      location.current.dropTargets.some((target) => target.data.remove);

    if (!source || cancelled || (!placement && !removing)) {
      this.#reset();
      return;
    }

    if (removing) {
      this.#reset();
      if (!this.#isLibraryElement(source)) {
        fldElementData.get(source)?.destroy();
      }
      return;
    }

    const {target, before} = placement!;
    this.#reset();
    this.#settle(source, (el) =>
      target.matches('.fld-tabcontent')
        ? target.append(el)
        : before
          ? target.before(el)
          : target.after(el)
    );
  }

  /**
   * Puts `source` in the layout with `insert`, as a copy if it's a library
   * element, and updates the config: its own tab's, and the one it left.
   */
  #settle(source: HTMLElement, insert: (element: HTMLElement) => void): void {
    if (this.#isLibraryElement(source)) {
      const element = this.#designer.cloneLibraryElementForSelection(source);
      insert(element);
      const tab = this.#tabOf(element);
      if (tab) {
        const fldElement = tab.initElement(element);
        fldElement.onSelect();
        fldElement.updatePositionInConfig();
      }
      return;
    }

    const fldElement = fldElementData.get(source);
    const originalTab = fldElement?.tab;
    insert(source);
    const tab = this.#tabOf(source);
    this.updatePositions();

    if (!fldElement || !originalTab || !tab) {
      return;
    }

    if (tab !== originalTab) {
      const config = fldElement.config;
      originalTab.updateConfig((tabConfig: any) => {
        const index = fldElement.index;
        if (index === -1) {
          return false;
        }
        tabConfig.elements.splice(index, 1);
        return tabConfig;
      });
      fldElement.tab = tab;
      fldElement.config = config;
    }

    fldElement.updatePositionInConfig();
  }

  #tabOf(element: HTMLElement) {
    const tabEl = element.closest('.fld-tab');
    return tabEl ? fldTabData.get(tabEl) : undefined;
  }

  #reset(): void {
    this.#source?.classList.remove('cp-drag-source');
    this.#source = null;
    this.#place(null);
    document.body.classList.remove('dragging');
  }
}
