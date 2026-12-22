/**
 * The line showing where a dragged item will land, for lists drawn outside
 * Vue (`SortableList`, the field layout designer), in the middle of the gap
 * beside the item it's placed against. The dragged items stay where they
 * are, so nothing shifts while it moves.
 *
 * It's a popover in the top layer, placed in viewport coordinates, so it's
 * drawn over whatever dialog or slideout the list is in. A drop into an empty
 * list, where there's no gap to draw in, marks the list (`cp-drop-target`)
 * instead.
 */
export class DropLine {
  #line: HTMLElement | null = null;
  #into: Element | null = null;

  /**
   * Draws the line on `target`'s side, before or after it in reading order,
   * along `axis`.
   */
  show(
    target: Element,
    before: boolean,
    axis: 'vertical' | 'horizontal'
  ): void {
    this.#markInto(null);
    const line = this.#lineFor(axis);
    const rect = drawnRect(target);
    const parent = target.parentElement;
    const style = parent ? getComputedStyle(parent) : null;
    const rawGap = style
      ? axis === 'vertical'
        ? style.rowGap
        : style.columnGap
      : '0px';
    const gap = parseFloat(rawGap) || 0;
    // The ring's size: the line's box is as thick as it.
    const terminal = axis === 'vertical' ? line.offsetHeight : line.offsetWidth;

    if (axis === 'vertical') {
      const y = before ? rect.top - gap / 2 : rect.bottom + gap / 2;
      const rtl = getComputedStyle(target).direction === 'rtl';
      line.style.top = `${y - terminal / 2}px`;
      line.style.left = `${rtl ? rect.left : rect.left - terminal / 2}px`;
      line.style.width = `${rect.width + terminal / 2}px`;
      line.style.height = '';
      return;
    }

    const rtl = getComputedStyle(target).direction === 'rtl';
    // Before an item is on its left in left-to-right text.
    const onLeft = before !== rtl;
    const x = onLeft ? rect.left - gap / 2 : rect.right + gap / 2;
    line.style.left = `${x - terminal / 2}px`;
    line.style.top = `${rect.top - terminal / 2}px`;
    line.style.height = `${rect.height + terminal / 2}px`;
    line.style.width = '';
  }

  /** Marks `list` as where the item would land, as it has no items to draw a line beside. */
  showInto(list: Element): void {
    this.#removeLine();
    this.#markInto(list);
  }

  hide(): void {
    this.#removeLine();
    this.#markInto(null);
  }

  #lineFor(axis: 'vertical' | 'horizontal'): HTMLElement {
    const className = `cp-drop-line cp-drop-line--${axis === 'vertical' ? 'horizontal' : 'vertical'}`;

    if (this.#line?.className !== className) {
      this.#removeLine();
      const line = document.createElement('div');
      line.className = className;
      line.setAttribute('aria-hidden', 'true');
      line.popover = 'manual';
      document.body.append(line);
      // Older DOMs, such as the unit tests', have no popovers.
      line.showPopover?.();
      this.#line = line;
    }

    return this.#line!;
  }

  #removeLine(): void {
    this.#line?.remove();
    this.#line = null;
  }

  #markInto(list: Element | null): void {
    if (this.#into === list) {
      return;
    }

    this.#into?.classList.remove('cp-drop-target');
    list?.classList.add('cp-drop-target');
    this.#into = list;
  }
}

/**
 * Where `target` is drawn: its own box if it paints one, or else its
 * children's extent, as a list item's chip can be narrower than the item.
 */
function drawnRect(target: Element): DOMRect {
  // An item that paints a box, such as a bordered row, is what's drawn.
  if (paintsBox(target)) {
    return target.getBoundingClientRect();
  }

  // Otherwise what it holds is, such as a chip narrower than its list item.
  // A child without a box of its own (`display: contents`) is drawn by its
  // children, and a component's by what it renders in its shadow root.
  const drawn = (element: Element | ShadowRoot): Element[] =>
    [...element.children].flatMap((child) =>
      getComputedStyle(child).display === 'contents'
        ? drawn(child.shadowRoot ?? child)
        : child.getClientRects().length
          ? [child]
          : []
    );
  const rects = drawn(target).map((child) => child.getBoundingClientRect());

  if (!rects.length) {
    return target.getBoundingClientRect();
  }

  const left = Math.min(...rects.map((rect) => rect.left));
  const top = Math.min(...rects.map((rect) => rect.top));
  const right = Math.max(...rects.map((rect) => rect.right));
  const bottom = Math.max(...rects.map((rect) => rect.bottom));

  return new DOMRect(left, top, right - left, bottom - top);
}

/** Whether the element draws a border, background, or shadow of its own. */
function paintsBox(element: Element): boolean {
  const style = getComputedStyle(element);

  return (
    style.display !== 'contents' &&
    (parseFloat(style.borderTopWidth) > 0 ||
      parseFloat(style.borderLeftWidth) > 0 ||
      style.backgroundColor !== 'rgba(0, 0, 0, 0)' ||
      style.backgroundImage !== 'none' ||
      style.boxShadow !== 'none')
  );
}
