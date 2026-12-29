/** A slot beside an item: before it, or after it. */
export interface Slot {
  /** The item's index in the list passed to {@link closestSlot}. */
  index: number;
  after: boolean;
}

/**
 * The slot a drag at `point` lands in, as Garnish's sorts chose it: beside
 * the item closest to the pointer, on the side of its middle the pointer is
 * on. So a drop anywhere in a list's row, including the gaps between items
 * and the space past the last one, has a slot.
 *
 * Items that aren't rendered, such as a lifted one, and nulls are skipped.
 * In a right-to-left horizontal list, an item's right side comes before it.
 */
export function closestSlot(
  items: ReadonlyArray<Element | null | undefined>,
  point: {clientX: number; clientY: number},
  axis: 'vertical' | 'horizontal'
): Slot | null {
  const {clientX: x, clientY: y} = point;
  let closest: {index: number; rect: DOMRect} | null = null;
  let closestDistance = Infinity;

  items.forEach((item, index) => {
    if (!item || item.getClientRects().length === 0) {
      return;
    }

    const rect = item.getBoundingClientRect();
    const distance = Math.hypot(
      Math.max(rect.left - x, 0, x - rect.right),
      Math.max(rect.top - y, 0, y - rect.bottom)
    );

    if (distance < closestDistance) {
      closest = {index, rect};
      closestDistance = distance;
    }
  });

  if (!closest) {
    return null;
  }

  const {index, rect} = closest as {index: number; rect: DOMRect};

  if (axis === 'vertical') {
    return {index, after: y > rect.top + rect.height / 2};
  }

  const pastMiddle = x > rect.left + rect.width / 2;
  const rtl = getComputedStyle(items[index]!).direction === 'rtl';

  return {index, after: pastMiddle !== rtl};
}
