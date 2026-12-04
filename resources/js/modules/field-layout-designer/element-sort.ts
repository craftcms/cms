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
import type {DragLocationHistory} from '@atlaskit/pragmatic-drag-and-drop/types';
import {setDragPreview} from '@/common/utils/drag-preview';
import {fldElementData, fldTabData} from './support';
import type {FieldLayoutDesigner} from './field-layout-designer';

/** Elements within a layout element that a drag can't start from. */
const NOT_DRAGGABLE =
  'craft-action-menu, craft-slide-picker-button, craft-button, button, a[href], input';

/** Where the dragged element would go: next to `target`, before or after it. */
interface Placement {
  target: Element;
  before: boolean;
}

/**
 * Drags layout elements between and within tabs, with pragmatic drag-and-drop
 * and the shadow placeholder other lists use: a placed element leaves its
 * slot, and a placeholder its height (`cp-drag-shadow`) takes the slot it
 * would land in.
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
  #shadow: HTMLElement | null = null;
  #source: HTMLElement | null = null;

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
      this.#cleanups.push(this.#registerTab(tab));
      for (const element of this.#placedElements(tab)) {
        this.#cleanups.push(this.#registerElement(element));
      }
    }

    const library: HTMLElement | null = designer.$libraryContainer;
    if (library) {
      this.#cleanups.push(this.#registerRemoveArea(library));
      for (const element of library.querySelectorAll<HTMLElement>(
        '.fld-element'
      )) {
        this.#cleanups.push(this.#registerSource(element));
      }
    }

    this.#cleanups.push(this.#registerRemoveArea(designer.$container));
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

  #registerElement(element: HTMLElement): () => void {
    return combine(
      this.#draggable(element),
      dropTargetForElements({
        element,
        canDrop: this.#canDrop,
        // Keeps the shadow where it was while the pointer crosses a gap.
        getIsSticky: () => true,
        getData: ({input}) =>
          attachClosestEdge(
            {element},
            {element, input, allowedEdges: ['top', 'bottom']}
          ),
      })
    );
  }

  #registerSource(element: HTMLElement): () => void {
    return this.#draggable(element);
  }

  /**
   * The tab's content, rather than the whole tab, which `TabSort` registers.
   * An element can only be one drop target.
   */
  #registerTab(tab: HTMLElement): () => void {
    const content = tab.querySelector<HTMLElement>(':scope > .fld-tabcontent');
    if (!content) {
      return () => {};
    }

    return dropTargetForElements({
      element: content,
      canDrop: this.#canDrop,
      getData: () => ({tab}),
    });
  }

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

  /**
   * Takes a placed element out of its tab, once the browser has its picture,
   * and puts the shadow in its slot. A library element stays, faded.
   */
  #lift(element: HTMLElement): void {
    this.#source = element;
    document.body.classList.add('dragging');

    if (this.#isLibraryElement(element)) {
      element.classList.add('cp-drag-source');
      return;
    }

    this.#placeShadow({target: element, before: true});
    element.classList.add('cp-drag-lifted');
  }

  /** Moves the shadow to where the element would land now. */
  #follow(location: DragLocationHistory): void {
    const placement = this.#placementFor(location);

    if (placement) {
      this.#placeShadow(placement);
    } else if (!this.#source || !this.#isMandatory(this.#source)) {
      // Letting go here takes the element out, or does nothing, so the
      // shadow goes. A mandatory element's stays where it last was.
      this.#removeShadow();
    }
  }

  /**
   * Where the element would land: beside the element under the pointer, or
   * in the tab under it, where the shadow already is or at its end. Null
   * outside the tabs.
   */
  #placementFor(location: DragLocationHistory): Placement | null {
    for (const target of location.current.dropTargets) {
      const element = target.data.element;
      if (element instanceof HTMLElement) {
        return {
          target: element,
          before: extractClosestEdge(target.data) === 'top',
        };
      }

      const tab = target.data.tab;
      if (tab instanceof HTMLElement) {
        const content = tab.querySelector(':scope > .fld-tabcontent');
        if (!content) {
          return null;
        }
        if (this.#shadow?.parentElement === content) {
          return {target: this.#shadow, before: true};
        }
        const addBtn = content.querySelector(
          ':scope > [command="--add-field"]'
        );
        return addBtn
          ? {target: addBtn, before: true}
          : {target: content, before: false};
      }
    }

    return null;
  }

  /**
   * Puts the shadow at `placement`, as tall as the dragged element. A
   * placement after a tab's content element appends to it.
   */
  #placeShadow(placement: Placement): void {
    if (!this.#shadow) {
      if (!this.#source) {
        return;
      }
      this.#shadow = document.createElement('div');
      this.#shadow.className = 'cp-drag-shadow';
      this.#shadow.setAttribute('aria-hidden', 'true');
      this.#shadow.style.blockSize = `${this.#source.getBoundingClientRect().height}px`;
    }

    const {target, before} = placement;
    if (target === this.#shadow) {
      return;
    }

    if (target.matches('.fld-tabcontent')) {
      if (target.lastElementChild !== this.#shadow) {
        target.append(this.#shadow);
      }
      return;
    }

    const sibling = before
      ? target.previousElementSibling
      : target.nextElementSibling;
    if (sibling === this.#shadow) {
      return;
    }

    if (before) {
      target.before(this.#shadow);
    } else {
      target.after(this.#shadow);
    }
  }

  #removeShadow(): void {
    this.#shadow?.remove();
    this.#shadow = null;
  }

  #drop(location: DragLocationHistory): void {
    const source = this.#source;
    const shadow = this.#shadow;
    // Escape, or letting go outside the designer, ends over no target.
    const cancelled = location.current.dropTargets.length === 0;
    const removing =
      !cancelled &&
      !shadow?.isConnected &&
      location.current.dropTargets.some((target) => target.data.remove);

    if (!source || cancelled || (!shadow?.isConnected && !removing)) {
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

    const tabEl = shadow!.closest('.fld-tab');
    const tab = tabEl ? fldTabData.get(tabEl) : undefined;

    if (this.#isLibraryElement(source)) {
      const element = this.#designer.cloneLibraryElementForSelection(source);
      shadow!.replaceWith(element);
      this.#reset();
      if (tab) {
        const fldElement = tab.initElement(element);
        fldElement.onSelect();
        fldElement.updatePositionInConfig();
      }
      return;
    }

    const fldElement = fldElementData.get(source);
    const originalTab = fldElement?.tab;
    shadow!.replaceWith(source);
    this.#reset();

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

  #reset(): void {
    this.#source?.classList.remove('cp-drag-source', 'cp-drag-lifted');
    this.#source = null;
    this.#removeShadow();
    document.body.classList.remove('dragging');
  }
}
