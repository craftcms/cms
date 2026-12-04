import {preserveOffsetOnSource} from '@atlaskit/pragmatic-drag-and-drop/element/preserve-offset-on-source';
import {setCustomNativeDragPreview} from '@atlaskit/pragmatic-drag-and-drop/element/set-custom-native-drag-preview';
import type {Input} from '@atlaskit/pragmatic-drag-and-drop/types';

/**
 * Clones `element` for a drag preview. `cloneNode()` copies attributes but not
 * properties, so web components in the clone would lose what was set on them
 * as properties (a color select's `value`, a slide picker's `min` and `max`)
 * and render as if new. Their reactive properties are copied across too, while
 * the clone's tree still matches the original's, before it's connected and
 * they add children of their own. Internal state is left behind.
 */
function cloneForDragPreview(element: HTMLElement): HTMLElement {
  const preview = element.cloneNode(true);
  if (!(preview instanceof HTMLElement)) {
    throw new Error('Expected an HTML drag preview.');
  }

  const sources = [element, ...element.querySelectorAll('*')];
  const clones = [preview, ...preview.querySelectorAll('*')];

  sources.forEach((source, index) => {
    const properties = (
      source.constructor as {
        elementProperties?: Map<PropertyKey, {state?: boolean} | undefined>;
      }
    ).elementProperties;
    const clone = clones[index];

    if (!properties || !clone) {
      return;
    }

    for (const [name, options] of properties) {
      if (options?.state) {
        continue;
      }

      try {
        (clone as unknown as Record<PropertyKey, unknown>)[name] = (
          source as unknown as Record<PropertyKey, unknown>
        )[name];
      } catch {
        // A read-only property; the clone keeps its own.
      }
    }
  });

  return preview;
}

/**
 * Sets a drag's preview to `element` as it's drawn, held where it was picked
 * up. Call it from a pragmatic draggable's `onGenerateDragPreview`.
 */
export function setDragPreview(
  element: HTMLElement,
  nativeSetDragImage: DataTransfer['setDragImage'] | null,
  input: Input
): void {
  const rect = element.getBoundingClientRect();

  // The element itself, as it's drawn, held where it was picked up. A
  // clone would lose its web components' properties and the content
  // they render for themselves (a color select's swatch, say).
  if (!(element instanceof HTMLTableRowElement)) {
    // Its own compositing layer while the browser captures it. Without
    // one, inside a scrolling container (such as a popover's), Chrome
    // takes in what's around it and positions it from the container's
    // top rather than its own.
    const willChange = element.style.willChange;
    element.style.willChange = 'transform';
    nativeSetDragImage?.(
      element,
      input.clientX - rect.left,
      input.clientY - rect.top
    );
    requestAnimationFrame(() => {
      element.style.willChange = willChange;
    });

    return;
  }

  // A table row is drawn in a table of its own, its cells as wide as
  // they are in place.
  setCustomNativeDragPreview({
    getOffset: preserveOffsetOnSource({
      element,
      input,
    }),
    render({container}) {
      // Clone the element for the drag preview (must be synchronous)
      const preview = cloneForDragPreview(element);
      preview.style.width = `${rect.width}px`;
      preview.style.height = `${rect.height}px`;
      const sourceTable = element.closest('table')!;
      const table = sourceTable.cloneNode(false) as HTMLTableElement;
      table.style.width = `${sourceTable.getBoundingClientRect().width}px`;
      table.style.tableLayout = 'fixed';

      [...preview.children].forEach((cell, index) => {
        const sourceCell = element.cells[index]!;
        const previewCell = cell as HTMLElement;
        previewCell.style.boxSizing = 'border-box';
        previewCell.style.width = `${sourceCell.getBoundingClientRect().width}px`;
      });

      table.createTBody().appendChild(preview);
      container.appendChild(table);

      return () => preview.remove();
    },
    nativeSetDragImage,
  });
}
