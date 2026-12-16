import { expect } from "vite-plus/test";
import { composedContains } from "@craftcms/ui/utilities/focus-out";
import { describeElement } from "./expect-unobscured";

/**
 * Asserts that `element` is a pointer target of its own: its box is at least
 * `min` pixels each way, and a click at its center and 1px inside the middle of
 * each edge lands on it, not on a neighbour pulled over it (WCAG 2.5.8 Target
 * Size, Minimum). Corners aren't checked: browsers don't hit-test the part of a
 * rounded corner outside the curve, so they'd fail on every rounded button.
 *
 * Pass the element that paints the box, such as the `craft-button` inside a
 * component's shadow root, not a host whose box can differ from it. Points are
 * hit-tested down through shadow roots, so a neighbour's shadow content counts.
 * This needs real layout, so call it from a `*.browser.test.ts` file.
 */
export function expectOwnTarget(element: Element, min = 24): void {
  element.scrollIntoView({ block: "nearest", inline: "nearest" });

  const rect = element.getBoundingClientRect();
  expect(
    rect.width >= min && rect.height >= min,
    `${describeElement(element)} is ${rect.width}×${rect.height}, under ${min}×${min}`,
  ).toBe(true);

  const { left, top, right, bottom } = rect;
  const midX = left + rect.width / 2;
  const midY = top + rect.height / 2;
  const points: Array<[string, number, number]> = [
    ["center", midX, midY],
    ["start edge", left + 1, midY],
    ["end edge", right - 1, midY],
    ["top edge", midX, top + 1],
    ["bottom edge", midX, bottom - 1],
  ];

  const taken = points.flatMap(([name, x, y]) => {
    const hit = deepElementFromPoint(x, y);

    return hit && composedContains(element, hit)
      ? []
      : [`${name}: ${hit ? describeElement(hit) : "outside the viewport"}`];
  });

  expect(taken, `${describeElement(element)} loses clicks`).toEqual([]);
}

/** The innermost element at a point, looking inside open shadow roots. */
function deepElementFromPoint(x: number, y: number): Element | null {
  let hit = document.elementFromPoint(x, y);

  while (hit?.shadowRoot) {
    const inner = hit.shadowRoot.elementFromPoint(x, y);
    if (!inner || inner === hit) {
      break;
    }
    hit = inner;
  }

  return hit;
}
