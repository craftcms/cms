import {
  bod,
  Drag,
  FX_DURATION,
  getDist,
  getOffset,
  getOuterHeight,
  getUserPreferredAnimationDuration,
  hasAttr,
  hitTest,
  prefersReducedMotion,
} from '@craftcms/garnish';
import {fldElementData, fldTabData, isSidebarTab} from './support';
import type {FieldLayoutDesigner} from './field-layout-designer';

/**
 * Drag-sort logic for tabs and elements. Native DOM port of the legacy
 * `Craft.FieldLayoutDesigner.BaseDrag` / `.TabDrag` / `.ElementDrag` onto the
 * modern `@craftcms/garnish` `Drag`.
 *
 * The parent-owned `$items`, `$draggee`, and `helpers` are already native
 * `Element[]`/`HTMLElement[]` arrays (not jQuery collections), so the array math
 * uses {@link union}/{@link without}/`filter`. FLD's own `$insertion`/`$caboose`
 * are native elements too.
 */

/** Coerce an array / element / null into a native `Element[]`. */
function toEls(x: any): Element[] {
  if (x == null) {
    return [];
  }
  if (Array.isArray(x)) {
    return x;
  }
  return [x];
}

/** Union of a native array with anything coercible, deduped (legacy `$().add()`). */
function union(a: Element[], b: any): Element[] {
  const set = new Set<Element>(a);
  for (const el of toEls(b)) {
    set.add(el);
  }
  return [...set];
}

/** `a` minus anything coercible (legacy `$items.not(b)`). */
function without(a: Element[], b: any): Element[] {
  const remove = new Set<Element>(toEls(b));
  return a.filter((el) => !remove.has(el));
}

interface Midpoint {
  left: number;
  top: number;
}

/** Native replacement for the legacy `$item.data('midpoint', …)`. */
const midpointData = new WeakMap<Element, Midpoint>();

export class BaseDrag extends Drag {
  designer: FieldLayoutDesigner;
  $insertion: HTMLElement | null = null;
  showingInsertion = false;
  $caboose: HTMLElement[] = [];

  /**
   * Constructor — `super(null, settings)` first (we can't reference
   * `this.designer` before `super()`), then resolve the initial item set.
   */
  constructor(designer: FieldLayoutDesigner, settings?: any) {
    super(null, settings);
    this.designer = designer;
    this.addItems(this.findItems());
  }

  /** Overridden by subclasses. */
  findItems(): any {
    return [];
  }

  /** Overridden by subclasses. */
  createInsertion(): HTMLElement | null {
    return null;
  }

  /** Overridden by subclasses. */
  createCaboose(): HTMLElement[] {
    return [];
  }

  /**
   * On Drag Start
   */
  override onDragStart(): void {
    super.onDragStart();

    // Create the insertion
    this.$insertion = this.createInsertion();

    // Add the caboose
    this.$caboose = this.createCaboose();
    this.$items = union(this.$items, this.$caboose);

    bod.classList.add('dragging');
  }

  removeCaboose(): void {
    this.$items = without(this.$items, this.$caboose);
    this.$caboose.forEach((el) => el.remove());
  }

  swapDraggeeWithInsertion(): void {
    this.$draggee[0]!.before(this.$insertion!);
    this.$draggee.forEach((el) => el.remove());
    this.$items = union(without(this.$items, this.$draggee), this.$insertion);
    this.showingInsertion = true;
  }

  swapInsertionWithDraggee(): void {
    this.$insertion!.replaceWith(...this.$draggee);
    this.$items = union(without(this.$items, this.$insertion), this.$draggee);
    this.showingInsertion = false;
  }

  /** Sets item midpoints up front so we don't recompute them on every mouse move. */
  setMidpoints(): void {
    for (const item of this.$items) {
      if (!(item instanceof HTMLElement)) {
        continue;
      }
      // Skip library elements
      if (item.classList.contains('unused')) {
        continue;
      }

      // Skip the elements in a dragged layout group, which go with it.
      if (!item.isConnected) {
        midpointData.delete(item);
        continue;
      }

      // In page coordinates, like the pointer's, relative to the scroll
      // container's pointer-down scroll position. (getOffset() would add the
      // container's whole scroll offset, which the pointer doesn't have.)
      // A layout group by its header, so the elements in its box are closer.
      const rect = (
        item.querySelector(':scope > .fld-group__head') ?? item
      ).getBoundingClientRect();
      midpointData.set(item, {
        left: rect.left + window.scrollX + this.scrollDeltaX + rect.width / 2,
        top: rect.top + window.scrollY + this.scrollDeltaY + rect.height / 2,
      });
    }
  }

  /**
   * Returns the closest item to the cursor.
   */
  getClosestItem(): Element | null {
    let closestItem: Element | null = null;
    let closestItemMouseDiff: number | null = null;

    for (const item of this.$items) {
      const midpoint = midpointData.get(item);
      if (!midpoint) {
        continue;
      }

      const mouseDiff = getDist(
        midpoint.left,
        midpoint.top,
        this.mouseX! + this.scrollDeltaX,
        this.mouseY! + this.scrollDeltaY
      );

      if (closestItem === null || mouseDiff < closestItemMouseDiff!) {
        closestItem = item;
        closestItemMouseDiff = mouseDiff;
      }
    }

    return closestItem;
  }

  checkForNewClosestItem(): void {
    // Is there a new closest item?
    const closestItem = this.getClosestItem();

    if (closestItem === this.$insertion) {
      return;
    }

    if (closestItem) {
      if (
        this.showingInsertion &&
        this.$items.indexOf(this.$insertion!) <
          this.$items.indexOf(closestItem) &&
        closestItem instanceof HTMLElement &&
        !this.$caboose.includes(closestItem)
      ) {
        closestItem.after(this.$insertion!);
      } else {
        closestItem.before(this.$insertion!);
      }
    }

    // we only want to do it all if there's at least one tab in the layout
    if (this.designer.tabElements().length > 0) {
      this.$items = union(this.$items, this.$insertion);
      this.showingInsertion = true;
      this.setMidpoints();
    }
  }

  /**
   * On Drag Stop
   */
  override onDragStop(): void {
    if (this.showingInsertion) {
      this.swapInsertionWithDraggee();
    }

    this.removeCaboose();

    // return the helpers to the draggees
    const first = this.$draggee[0];
    const offset = first ? getOffset(first) : null;
    if (!offset || (offset.top === 0 && offset.left === 0)) {
      for (const el of this.$draggee) {
        el.style.display = this.draggeeDisplay ?? '';
        el.style.visibility = 'visible';
        this._fade(el, 0, 1);
      }
      const helper = this.helpers[0];
      if (helper) {
        this._fade(helper, 1, 0, () => {
          this._showDraggeeFallback();
        });
      } else {
        this._showDraggeeFallback();
      }
    } else {
      this.returnHelpersToDraggees();
    }

    super.onDragStop();

    bod.classList.remove('dragging');
  }

  /**
   * Opacity tween via the Web Animations API (reduced-motion gated), replacing
   * the legacy jQuery `.animate({opacity})`. Runs `onDone` when it lands.
   */
  private _fade(
    el: HTMLElement,
    from: number,
    to: number,
    onDone?: () => void
  ): void {
    el.style.opacity = String(to);
    if (prefersReducedMotion()) {
      onDone?.();
      return;
    }
    const anim = el.animate([{opacity: from}, {opacity: to}], {
      duration: getUserPreferredAnimationDuration(FX_DURATION),
      fill: 'forwards',
    });
    if (onDone) {
      anim.addEventListener('finish', onDone, {once: true});
      anim.addEventListener('cancel', onDone, {once: true});
    }
  }

  /**
   * Replicates the modern (private) `Drag._showDraggee` for the legacy
   * "fade in place" branch above: remove the helpers, restore the draggee(s),
   * then fire the return hook.
   */
  private _showDraggeeFallback(): void {
    for (const helper of this.helpers) {
      helper.remove();
    }
    this.helpers = [];

    this.$draggee.forEach((el) => {
      el.style.display = this.draggeeDisplay ?? '';
      el.style.visibility = '';
    });

    this.onReturnHelpersToDraggees();
  }
}

export class TabDrag extends BaseDrag {
  /**
   * Constructor
   */
  constructor(designer: FieldLayoutDesigner) {
    super(designer, {
      handle: '.tab',
    });
  }

  override findItems(): any {
    return this.designer.tabElements();
  }

  /** Whether a sidebar tab is being dragged. */
  get draggingSidebarTab(): boolean {
    return isSidebarTab(this.$draggee[0]!);
  }

  /**
   * Whether an element sits in the content tabs' column, which is the only
   * one the grid lays out.
   */
  inContentColumn(el: Element | null): boolean {
    return el?.parentElement === this.designer.$contentTabContainer;
  }

  /**
   * On Drag Start
   */
  override onDragStart(): void {
    super.onDragStart();
    this.swapDraggeeWithInsertion();
    this.setMidpoints();
  }

  override swapDraggeeWithInsertion(): void {
    const inContentColumn = this.inContentColumn(this.$draggee[0]!);
    super.swapDraggeeWithInsertion();
    if (inContentColumn) {
      this.designer.tabGrid?.removeItems(this.$draggee);
      this.designer.tabGrid?.addItems(this.$insertion);
    }
  }

  override swapInsertionWithDraggee(): void {
    const inContentColumn = this.inContentColumn(this.$insertion);
    if (inContentColumn) {
      this.designer.tabGrid?.removeItems(this.$insertion);
    }
    super.swapInsertionWithDraggee();
    if (inContentColumn) {
      this.designer.tabGrid?.addItems(this.$draggee);
    }
  }

  /**
   * Tabs can be dragged between the columns (which switches their type on
   * drop), so the insertion takes on the look, and grid membership, of
   * whichever column it moves into.
   */
  override checkForNewClosestItem(): void {
    const wasInContentColumn = this.inContentColumn(this.$insertion);
    super.checkForNewClosestItem();
    const isInContentColumn = this.inContentColumn(this.$insertion);

    if (!this.$insertion || wasInContentColumn === isInContentColumn) {
      return;
    }

    if (isInContentColumn) {
      this.designer.tabGrid?.addItems(this.$insertion);
    } else {
      this.designer.tabGrid?.removeItems(this.$insertion);
      this.$insertion.style.removeProperty('height');
    }

    this.$insertion.classList.toggle('fld-tab--sidebar', !isInContentColumn);
    this.setMidpoints();
  }

  /**
   * On Drag
   */
  override onDrag(): void {
    this.checkForNewClosestItem();
    super.onDrag();
  }

  /**
   * On Drag Stop
   */
  override onDragStop(): void {
    super.onDragStop();

    // "show" the tab, but make it invisible until its helper lands. With
    // reduced motion it has already landed and the tab is showing again.
    if (this.helpers.length) {
      for (const el of this.$draggee) {
        el.style.display = this.draggeeDisplay ?? '';
        el.style.visibility = 'hidden';
      }
    }

    const tab = fldTabData.get(this.$draggee[0]!);
    tab?.syncTypeWithColumn();
    tab?.updatePositionInConfig();
  }

  /**
   * Creates a caboose at the end of each column, so a tab can be dropped
   * after the last tab in either one (or into an empty sidebar column).
   */
  override createCaboose(): HTMLElement[] {
    const createCaboose = ($column: HTMLElement): HTMLElement => {
      const $caboose = document.createElement('div');
      $caboose.className = 'fld-tab fld-tab-caboose';
      $column.appendChild($caboose);
      return $caboose;
    };

    const $contentCaboose = createCaboose(this.designer.$contentTabContainer);
    this.designer.tabGrid?.addItems($contentCaboose);

    return [$contentCaboose, createCaboose(this.designer.$sidebarTabContainer)];
  }

  /**
   * Removes the caboose
   */
  override removeCaboose(): void {
    this.designer.tabGrid?.removeItems(
      this.$caboose.filter(($caboose) => this.inContentColumn($caboose))
    );
    super.removeCaboose();
  }

  /**
   * Creates the insertion
   */
  override createInsertion(): HTMLElement {
    const $draggee = this.$draggee[0]!;
    const $tab = $draggee.querySelector<HTMLElement>('.tab');
    const $tabContent = $draggee.querySelector<HTMLElement>('.fld-tabcontent');
    if (!$tab || !$tabContent) {
      throw new Error('The dragged field layout tab is incomplete.');
    }

    // The same shape as the dragged tab, box for box.
    const size = (el: HTMLElement) => el.getBoundingClientRect();
    const template = document.createElement('template');
    template.innerHTML = `
<div class="fld-tab fld-insertion${
      this.draggingSidebarTab ? ' fld-tab--sidebar' : ''
    }" style="height: ${size($draggee).height}px;">
  <div class="tabs"><div class="tab sel draggable"></div></div>
  <div class="fld-tabcontent" style="height: ${size($tabContent).height}px;"></div>
</div>
`.trim();
    const insertion = template.content.firstElementChild;
    if (!(insertion instanceof HTMLElement)) {
      throw new Error('The field layout insertion template is invalid.');
    }

    // The tab is sized by an invisible copy of the dragged tab's label, so it
    // takes the right shape in either column (a full label among content
    // tabs, the icon-only one among sidebar tabs) as the insertion moves.
    const $label = insertion.querySelector<HTMLElement>('.tab')!;
    for (let $child of Array.from($tab.children)) {
      if ($child.matches('craft-tooltip')) {
        continue;
      }
      // Just the menu's button, rather than a second live menu.
      if ($child.matches('craft-action-menu')) {
        const $invoker = $child.querySelector(':scope > [slot="invoker"]');
        if (!$invoker) {
          continue;
        }
        $child = $invoker;
      }
      const $copy = $child.cloneNode(true) as HTMLElement;
      $copy.removeAttribute('id');
      $copy
        .querySelectorAll('[id]')
        .forEach(($el) => $el.removeAttribute('id'));
      $label.appendChild($copy);
    }
    $label.inert = true;

    return insertion;
  }
}

export class ElementDrag extends BaseDrag {
  draggingLibraryElement = false;
  draggingField = false;
  draggingMultiInstanceElement = false;
  originalTab: any = null;
  /** Where the dragged element was, for a layout group's elements to stay. */
  $origin: Comment | null = null;

  /**
   * On Drag Start
   */
  override onDragStart(): void {
    super.onDragStart();

    const $draggee = this.$draggee[0]!;

    // Are we dragging an element from the library?
    this.draggingLibraryElement = $draggee.classList.contains('unused');

    // Is it a field?
    this.draggingField = $draggee.classList.contains('fld-field');

    // Can the element have multiple instances?
    this.draggingMultiInstanceElement = hasAttr(
      $draggee,
      'data-is-multi-instance'
    );

    // keep UI elements visible
    if (this.draggingLibraryElement && this.draggingMultiInstanceElement) {
      for (const el of this.$draggee) {
        el.style.display = this.draggeeDisplay ?? '';
        el.style.visibility = 'visible';
      }
    }

    // Swap the draggee with the insertion if dragging a selected item
    if (!this.draggingLibraryElement) {
      const tabEl = $draggee.closest('.fld-tab');
      this.originalTab = tabEl ? fldTabData.get(tabEl) : null;
      this.$origin = document.createComment('');
      $draggee.before(this.$origin);
      this.swapDraggeeWithInsertion();
    } else {
      this.originalTab = null;
    }

    this.setMidpoints();
  }

  /**
   * On Drag
   */
  override onDrag(): void {
    if (this.isDraggeeMandatory() || this.isHoveringOverTab()) {
      this.checkForNewClosestItem();
    } else if (this.showingInsertion) {
      this.$insertion?.remove();
      this.$items = without(this.$items, this.$insertion);
      this.showingInsertion = false;
      this.setMidpoints();
    }

    super.onDrag();
  }

  isDraggeeMandatory(): boolean {
    return hasAttr(this.$draggee[0]!, 'data-mandatory');
  }

  isHoveringOverTab(): boolean {
    return this.designer
      .tabElements()
      .some(($tab) => hitTest(this.mouseX!, this.mouseY!, $tab));
  }

  override findItems(): any {
    // Return all of the in-use layout elements. (We'll add the library elements via initLibraryElement().)
    return Array.from(
      this.designer.$tabContainer.querySelectorAll('.fld-element')
    );
  }

  /**
   * Creates the caboose
   */
  override createCaboose(): HTMLElement[] {
    const $caboose: HTMLElement[] = [];
    const $fieldContainers = this.designer.$tabContainer.querySelectorAll(
      ':is(.fld-tabs__content, .fld-tabs__sidebar) > .fld-tab > .fld-tabcontent'
    );

    for (const $fieldContainer of $fieldContainers) {
      const $div = document.createElement('div');
      const $addBtn = $fieldContainer.querySelector('[command="--add-field"]');
      if ($addBtn) {
        $addBtn.before($div);
      } else {
        $fieldContainer.appendChild($div);
      }
      $caboose.push($div);
    }

    // The end of each layout group's box, unless what's dragged would end it
    if (!hasAttr(this.$draggee[0]!, 'data-ends-group')) {
      for (const $body of this.designer.$tabContainer.querySelectorAll(
        '.fld-group__body'
      )) {
        const $div = document.createElement('div');
        $div.className = 'fld-group__caboose';
        $body.appendChild($div);
        $caboose.push($div);
      }
    }

    return $caboose;
  }

  /** Keeps headings, horizontal rules, and layout groups out of layout groups. */
  override checkForNewClosestItem(): void {
    super.checkForNewClosestItem();

    const $group = this.$insertion?.parentElement?.closest('.fld-group');
    if ($group && hasAttr(this.$draggee[0]!, 'data-ends-group')) {
      // Before or after the group, whichever half of it the pointer is over
      const rect = $group.getBoundingClientRect();
      if (this.mouseY! - window.scrollY > rect.top + rect.height / 2) {
        $group.after(this.$insertion!);
      } else {
        $group.before(this.$insertion!);
      }
      this.setMidpoints();
    }
  }

  /**
   * Creates the insertion
   */
  override createInsertion(): HTMLElement {
    const $insertion = document.createElement('div');
    $insertion.className = 'fld-element fld-insertion';
    $insertion.style.height = `${getOuterHeight(this.$draggee[0]!)}px`;
    return $insertion;
  }

  /**
   * On Drag Stop
   */
  override onDragStop(): void {
    const showingInsertion = this.showingInsertion;
    if (showingInsertion) {
      if (this.draggingLibraryElement) {
        const draggee = this.$draggee[0];
        if (!draggee) {
          throw new Error('Field layout drag requires a draggee.');
        }
        // Clone the element and set this.$draggee to the clone, as if we were dragging that all along
        this.$draggee = [
          this.designer.cloneLibraryElementForSelection(draggee),
        ];
      }
    } else if (!this.draggingLibraryElement) {
      const $draggee = this.$draggee[0]!;
      const $libraryElement = this.draggingField
        ? this.designer.$fields.find((el: HTMLElement) =>
            el.matches(`[data-attribute="${$draggee.dataset.attribute}"]`)
          )
        : this.designer.$uiLibraryElements.find((el: HTMLElement) =>
            el.matches(`[data-type="${$draggee.dataset.type}"]`)
          );

      if (this.draggingField && $libraryElement) {
        // show the field in the library
        $libraryElement.classList.remove('hidden');
        $libraryElement.closest('.fld-field-group')?.classList.remove('hidden');
      }

      // Destroy the original element, leaving a layout group's elements where
      // it was
      const element = fldElementData.get($draggee);
      if (element?.isGroup) {
        this.$origin?.before(
          ...element.childElements.map((child) => child.$container)
        );
      }
      element?.destroy();

      // Set this.$draggee to the library element, as if we were dragging that all along
      this.$draggee = $libraryElement ? [$libraryElement] : [];
    }

    this.$origin?.remove();
    this.$origin = null;

    super.onDragStop();

    // Keep the element hidden until its helper lands. With reduced motion it
    // has already landed and the element is showing again.
    if (this.helpers.length) {
      for (const el of this.$draggee) {
        el.style.display = this.draggeeDisplay ?? '';
        el.style.visibility =
          this.draggingField || showingInsertion ? 'hidden' : 'visible';
      }
    }

    if (showingInsertion) {
      const tabEl = this.$draggee[0]?.closest('.fld-tab');
      const tab = tabEl ? fldTabData.get(tabEl) : undefined;
      let element: any;

      if (this.draggingLibraryElement) {
        element = tab!.initElement(this.$draggee[0]);
        element.onSelect();
      } else {
        element = fldElementData.get(this.$draggee[0]!);

        // New tab?
        if (tab !== this.originalTab) {
          element.moveToTab(tab);
        }
      }

      element.updatePositionInConfig();
    }
  }
}
