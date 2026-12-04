import {
  type ComponentPublicInstance,
  nextTick,
  onMounted,
  onUnmounted,
  reactive,
  ref,
  watch,
} from 'vue';
import type {ReorderPosition} from '@craftcms/ui';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {ReorderSession} from '@craftcms/ui/utilities/reorder-session';
import {announce} from '@/common/announcer';
import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/element/adapter';
import type {ElementDragPayload} from '@atlaskit/pragmatic-drag-and-drop/element/adapter';
import {
  attachClosestEdge,
  type Edge,
  extractClosestEdge,
} from '@atlaskit/pragmatic-drag-and-drop-hitbox/closest-edge';
import {preserveOffsetOnSource} from '@atlaskit/pragmatic-drag-and-drop/element/preserve-offset-on-source';
import {setCustomNativeDragPreview} from '@atlaskit/pragmatic-drag-and-drop/element/set-custom-native-drag-preview';
import {getReorderDestinationIndex} from '@atlaskit/pragmatic-drag-and-drop-hitbox/util/get-reorder-destination-index';
import {
  attachInstruction,
  extractInstruction,
  type Instruction,
  type ItemMode,
} from '@atlaskit/pragmatic-drag-and-drop-hitbox/tree-item';
import {combine} from '@atlaskit/pragmatic-drag-and-drop/combine';

export type Axis = 'vertical' | 'horizontal';

// States for the item being dragged
export type DragState =
  | {type: 'idle'}
  | {type: 'is-dragging'; rect: DOMRect}
  | {type: 'is-dragging-and-left-self'; rect: DOMRect};

/** An item being dragged, as another list sees it. */
export interface DraggedItem {
  /** The dragging list's `type`, if it set one. */
  type?: string;
  id: string | number;
}

/**
 * Makes the list a tree, such as a structure's rows: an item's upper or lower
 * edge places the dragged item before or after it, its middle makes it the
 * item's first child, and dragging left past the last item of a group moves
 * it out to an ancestor's level (pragmatic's tree-item hitbox).
 */
export interface DragTreeOptions {
  /** The item's level, counted from 1 at the top. */
  getLevel: (id: string | number) => number;
  /** How far each level is indented, in pixels. */
  indentPerLevel: number;
  /** The element the indentation is measured from, if not the item. */
  getIndentElement?: (item: HTMLElement) => Element;
  /** Whether the dragged item can go anywhere near the target at all. */
  canDrop?: (sourceId: string | number, targetId: string | number) => boolean;
  /** Drops to refuse for the dragged item over a target. */
  blocked?: (
    sourceId: string | number,
    targetId: string | number
  ) => Array<Exclude<Instruction['type'], 'instruction-blocked'>>;
  onDrop: (
    sourceId: string | number,
    targetId: string | number,
    instruction: Instruction
  ) => void;
}

export interface UseDragAndDropOptions {
  /** The items' ids, in order. */
  getItemIds: () => Array<string | number>;
  /** A flat list's reorder. A tree reports its drops through `tree`. */
  onReorder?: (startIndex: number, finishIndex: number) => void;
  tree?: DragTreeOptions;
  enabled?: () => boolean;
  axis?: Axis;
  /** Tags this list's drags, so another list's `dropInto` can tell them apart. */
  type?: string;
  /**
   * Lets this list's items take a drag from another list dropped onto them,
   * rather than between them — a source dropped on a page, say. The list's own
   * items still only reorder.
   */
  dropInto?: {
    accepts: (dragged: DraggedItem, targetId: string | number) => boolean;
    onDrop: (targetId: string | number, dragged: DraggedItem) => void;
  };
}

type DragElementRef = Element | ComponentPublicInstance | null;

export interface UseDragAndDropReturn {
  /** Registers an item's element. Pass it as the item's `ref`. */
  setItemRef: (el: DragElementRef, id: string | number) => void;
  /** Registers the element that starts a drag, if not the whole item. */
  setHandleRef: (el: DragElementRef, id: string | number) => void;
  getDragState: (id: string | number) => DragState;
  /** The index of the item being dragged, or -1. */
  getDraggingIndex: () => number;
  /**
   * The gap the dragged item would land in, counted from 0 (before the first
   * item) to the item count (after the last), or null when there's nowhere
   * new to put it. The bottom of B and the top of C are the same gap, so a
   * list that draws its line from this can't draw it twice.
   */
  getDropIndex: () => number | null;
  /** The item another list's drag would be dropped onto, if any (`dropInto`). */
  getDropIntoId: () => string | number | null;
  /**
   * Which edge of the item `id` carries the drop line in a vertical list, if
   * any. Each gap is drawn by the item after it, and the gap after the last
   * item by that item, so a gap is only ever drawn once. Nothing is drawn
   * while the item would land back where it is.
   */
  getDropEdge: (id: string | number) => 'top' | 'bottom' | null;
  /** The item's place in the list, for its `craft-reorder-button`. */
  getPosition: (index: number) => ReorderPosition;
  /** In a tree, where the dragged item would go relative to the item `id`. */
  getInstruction: (id: string | number) => Instruction | null;
  /**
   * Moves the item at `index` from the keyboard, from its reorder button's
   * Move action (`craft-reorder-start`). While it runs, the list reports the
   * item as dragging and the chosen gap as its drop index, as for a pointer
   * drag.
   */
  startKeyboardMove: (options: KeyboardMoveOptions) => void;
  /**
   * Whether the item being dragged is moving from the keyboard, including
   * while `onReorder` runs for its drop.
   */
  isKeyboardMove: () => boolean;
}

export interface KeyboardMoveOptions {
  index: number;
  button: CraftReorderButton;
  /** The item's name, for announcements. */
  label: string;
  /**
   * How many items move together. Defaults to 1, or in a tree, to the item
   * and its descendants.
   */
  span?: number;
  /**
   * Moves the item into `gap`. Defaults to the list's `onReorder`, for an item
   * that moves alone, or in a tree, to its `onDrop`.
   */
  onCommit?: (gap: number) => void;
}

const idleDragState: DragState = {type: 'idle'};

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

/** Pragmatic's drag sources, drop targets, and monitor for one list. */
function createDragEngine(options: UseDragAndDropOptions) {
  const instanceId = Symbol('drag-instance');
  const itemDataKey = 'craftDragItem';

  const axis = options.axis ?? 'vertical';
  const allowedEdges: Edge[] =
    axis === 'vertical' ? ['top', 'bottom'] : ['left', 'right'];

  type ItemData = {
    craftDragItem: true;
    id: string | number;
    index: number;
    instanceId: symbol;
    type?: string;
    rect: DOMRect;
  };

  function isItemData(data: ElementDragPayload['data']): data is ItemData {
    return data[itemDataKey] === true;
  }

  function getItemData(
    id: string | number,
    index: number,
    rect: DOMRect
  ): ItemData {
    return {
      [itemDataKey]: true,
      id,
      index,
      instanceId,
      type: options.type,
      rect,
    };
  }

  /** A drag from this list, as opposed to one passing over from another. */
  function isOwnItem(data: ElementDragPayload['data']): data is ItemData {
    return isItemData(data) && data.instanceId === instanceId;
  }

  /** Whether another list's drag can be dropped onto the item `id`. */
  function acceptsInto(
    data: ElementDragPayload['data'],
    id: string | number
  ): data is ItemData {
    return (
      !!options.dropInto &&
      isItemData(data) &&
      data.instanceId !== instanceId &&
      options.dropInto.accepts({type: data.type, id: data.id}, id)
    );
  }

  const dropIntoId = ref<string | number | null>(null);

  function getDropIntoId(): string | number | null {
    return dropIntoId.value;
  }

  // Keyed by stringified id.
  const dragStates = reactive<Record<string, DragState>>({});
  const instructions = reactive<Record<string, Instruction | null>>({});

  function getInstruction(id: string | number): Instruction | null {
    return instructions[String(id)] ?? null;
  }

  /** How the tree-item hitbox treats the item at `index`. */
  function treeModeFor(tree: DragTreeOptions, index: number): ItemMode {
    const ids = options.getItemIds();
    const level = tree.getLevel(ids[index]!);
    const next = ids[index + 1];
    const nextLevel = next === undefined ? null : tree.getLevel(next);

    if (nextLevel !== null && nextLevel > level) {
      return 'expanded';
    }

    return nextLevel === null || nextLevel < level
      ? 'last-in-group'
      : 'standard';
  }

  const dropIndex = ref<number | null>(null);

  function getDropIndex(): number | null {
    return dropIndex.value;
  }

  /**
   * The target's closest edge, as the list reads it: in a right-to-left
   * horizontal list, an item's right edge comes before it.
   */
  function logicalEdge(target: {
    data: Record<string | symbol, unknown>;
    element: Element;
  }): Edge | null {
    const edge = extractClosestEdge(target.data);

    if (
      (edge === 'left' || edge === 'right') &&
      getComputedStyle(target.element).direction === 'rtl'
    ) {
      return edge === 'left' ? 'right' : 'left';
    }

    return edge;
  }

  /** The gap under the pointer, from the innermost drop target. */
  function updateDropIndex(
    source: ElementDragPayload,
    target:
      | {data: Record<string | symbol, unknown>; element: Element}
      | undefined
  ) {
    const sourceData = source.data;
    const targetData = target?.data;

    // A tree places its drops by instruction, not by gap.
    if (options.tree) {
      dropIndex.value = null;
      return;
    }

    // Over the dragged item itself it would stay where it is, which the item's
    // own placeholder already shows. Over another list — dropping onto one of
    // its items — it isn't going anywhere in this one.
    if (
      !targetData ||
      !isItemData(sourceData) ||
      !isOwnItem(targetData) ||
      targetData.id === sourceData.id
    ) {
      dropIndex.value = null;
      return;
    }

    const edge = logicalEdge(target);

    dropIndex.value =
      edge === 'bottom' || edge === 'right'
        ? targetData.index + 1
        : targetData.index;
  }

  function setDragState(id: string | number, state: DragState) {
    dragStates[String(id)] = state;
  }

  function getDragState(id: string | number): DragState {
    return dragStates[String(id)] ?? idleDragState;
  }

  function registerItem(
    element: HTMLElement,
    handleElement: HTMLElement | null,
    id: string | number,
    index: number
  ): () => void {
    const dragElement = handleElement ?? element;

    // Initialize state for this item so Vue can track it
    const key = String(id);
    if (!(key in dragStates)) {
      dragStates[key] = idleDragState;
    }

    return combine(
      draggable({
        element: dragElement,
        getInitialData: () =>
          getItemData(id, index, element.getBoundingClientRect()),
        onGenerateDragPreview({nativeSetDragImage, location}) {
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
              location.current.input.clientX - rect.left,
              location.current.input.clientY - rect.top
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
              input: location.current.input,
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
        },
        onDragStart({source}) {
          setDragState(id, {
            type: 'is-dragging',
            rect: isItemData(source.data)
              ? source.data.rect
              : element.getBoundingClientRect(),
          });
        },
        onDrop() {
          setDragState(id, idleDragState);

          // Native HTML drag swallows the trailing pointerup on the source, so
          // an interactive drag handle (e.g. a button) can stay stuck in
          // :hover. Briefly disabling pointer events forces the browser to drop
          // it. (`craft-button`'s own pressed state is released on `dragend`.)
          dragElement.style.pointerEvents = 'none';
          requestAnimationFrame(() => {
            dragElement.style.pointerEvents = '';
          });
        },
      }),
      dropTargetForElements({
        element,
        // Sticky keeps the line where it was while the pointer crosses the gap
        // between rows. A drop onto an item mustn't outlast the pointer leaving
        // it, or letting go anywhere would still drop it there.
        getIsSticky: ({source}) => isOwnItem(source.data),
        canDrop({source}) {
          if (isOwnItem(source.data)) {
            return options.tree?.canDrop?.(source.data.id, id) ?? true;
          }

          return acceptsInto(source.data, id);
        },
        getData({input, source}) {
          const tree = options.tree;

          if (tree) {
            return attachInstruction(
              getItemData(id, index, element.getBoundingClientRect()),
              {
                element: tree.getIndentElement?.(element) ?? element,
                input,
                currentLevel: tree.getLevel(id) - 1,
                indentPerLevel: tree.indentPerLevel,
                mode: treeModeFor(tree, index),
                block: isItemData(source.data)
                  ? tree.blocked?.(source.data.id, id)
                  : undefined,
              }
            );
          }

          return attachClosestEdge(
            getItemData(id, index, element.getBoundingClientRect()),
            {
              element,
              input,
              allowedEdges,
            }
          );
        },
        onDragEnter({source}) {
          if (!isOwnItem(source.data)) {
            dropIntoId.value = id;
          }
        },
        onDrag({source, self}) {
          if (options.tree && isOwnItem(source.data)) {
            instructions[String(id)] = extractInstruction(self.data);
          }
        },
        onDragLeave({source}) {
          instructions[String(id)] = null;

          if (!isOwnItem(source.data)) {
            if (dropIntoId.value === id) dropIntoId.value = null;
            return;
          }

          // If the dragged item is leaving itself, update its drag state
          if (source.data.id === id) {
            setDragState(id, {
              type: 'is-dragging-and-left-self',
              rect: source.data.rect,
            });
          }
        },
        onDrop({source, location}) {
          instructions[String(id)] = null;

          if (isOwnItem(source.data) || !isItemData(source.data)) return;

          dropIntoId.value = null;

          // Only the innermost target takes the drop.
          if (location.current.dropTargets[0]?.element === element) {
            options.dropInto?.onDrop(id, {
              type: source.data.type,
              id: source.data.id,
            });
          }
        },
      })
    );
  }

  function setupMonitor(): () => void {
    return monitorForElements({
      canMonitor({source}) {
        return isItemData(source.data) && source.data.instanceId === instanceId;
      },
      onDropTargetChange({location, source}) {
        updateDropIndex(source, location.current.dropTargets[0]);
      },
      onDrag({location, source}) {
        // Moving within a target changes its closest edge without changing
        // the target.
        updateDropIndex(source, location.current.dropTargets[0]);
      },
      onDrop({location, source}) {
        dropIndex.value = null;

        const target = location.current.dropTargets[0];
        if (!target) return;

        const sourceData = source.data;
        const targetData = target.data;

        // Dropped onto another list's item: that list handles it (`dropInto`).
        if (!isItemData(sourceData) || !isOwnItem(targetData)) return;

        if (options.tree) {
          const instruction = extractInstruction(targetData);

          if (
            instruction &&
            instruction.type !== 'instruction-blocked' &&
            targetData.id !== sourceData.id
          ) {
            options.tree.onDrop(sourceData.id, targetData.id, instruction);
          }

          return;
        }

        const startIndex = sourceData.index;
        const indexOfTarget = targetData.index;
        const closestEdgeOfTarget = logicalEdge(target);

        const finishIndex = getReorderDestinationIndex({
          startIndex,
          closestEdgeOfTarget,
          indexOfTarget,
          axis,
        });

        if (finishIndex !== startIndex) {
          options.onReorder?.(startIndex, finishIndex);
        }
      },
    });
  }

  return {
    registerItem,
    getDragState,
    getDropIndex,
    getDropIntoId,
    getInstruction,
    setupMonitor,
  };
}

/**
 * Makes a list's items draggable into a new order, with pragmatic
 * drag-and-drop. The list registers each item's element (and its handle's)
 * through `setItemRef` and `setHandleRef`, and draws from the state this
 * reports. `DragList` does both for most lists.
 */
export function useDragAndDrop(
  options: UseDragAndDropOptions
): UseDragAndDropReturn {
  const engine = createDragEngine(options);
  const itemEls = new Map<string, HTMLElement>();
  const handleEls = new Map<string, HTMLElement>();
  const cleanups: Array<() => void> = [];
  let monitorCleanup: (() => void) | null = null;
  let mounted = false;
  let refreshScheduled = false;

  function resolveElement(el: DragElementRef): HTMLElement | null {
    if (el instanceof HTMLElement) {
      return el;
    }

    if (el && !(el instanceof Element) && el.$el instanceof HTMLElement) {
      return el.$el;
    }

    return null;
  }

  function setRef(
    els: Map<string, HTMLElement>,
    el: DragElementRef,
    id: string | number
  ) {
    const key = String(id);
    const element = resolveElement(el);

    if (els.get(key) === (element ?? undefined)) {
      return;
    }

    if (element) {
      els.set(key, element);
    } else {
      els.delete(key);
    }

    scheduleRefresh();
  }

  function isEnabled(): boolean {
    return options.enabled?.() ?? true;
  }

  function scheduleRefresh() {
    if (!mounted || refreshScheduled) {
      return;
    }

    refreshScheduled = true;
    void nextTick(() => {
      refreshScheduled = false;

      if (mounted) {
        refresh();
      }
    });
  }

  function refresh() {
    cleanups.splice(0).forEach((cleanup) => cleanup());

    if (!isEnabled()) {
      return;
    }

    options.getItemIds().forEach((id, index) => {
      const itemEl = itemEls.get(String(id));

      if (itemEl) {
        cleanups.push(
          engine.registerItem(
            itemEl,
            handleEls.get(String(id)) ?? null,
            id,
            index
          )
        );
      }
    });
  }

  watch(() => options.getItemIds(), scheduleRefresh, {deep: true});
  watch(isEnabled, scheduleRefresh);

  onMounted(() => {
    mounted = true;
    monitorCleanup = engine.setupMonitor();
    scheduleRefresh();
  });

  onUnmounted(() => {
    mounted = false;
    cleanups.splice(0).forEach((cleanup) => cleanup());
    monitorCleanup?.();
  });

  const keyboardIndex = ref<number | null>(null);
  const keyboardGap = ref<number | null>(null);
  /** In a tree, the row the keyboard target is drawn on, and how. */
  const keyboardInstruction = ref<{
    id: string;
    instruction: Instruction;
  } | null>(null);
  let session: ReorderSession | null = null;
  let committingKeyboardMove = false;

  /** How many rows a tree item carries: itself and its descendants. */
  function treeSpan(tree: DragTreeOptions, index: number): number {
    const ids = options.getItemIds();
    const level = tree.getLevel(ids[index]!);
    let end = index + 1;

    while (end < ids.length && tree.getLevel(ids[end]!) > level) {
      end++;
    }

    return end - index;
  }

  /**
   * In a tree, the drop that puts the item at `from` into `gap` at `level`,
   * as the row it's drawn on and the hitbox instruction a pointer drop there
   * would give. Null if the tree refuses it.
   */
  function treeDrop(
    tree: DragTreeOptions,
    from: number,
    span: number,
    gap: number,
    level: number
  ): {id: string; instruction: Instruction} | null {
    const ids = options.getItemIds();
    const source = ids[from]!;
    // The item's own gap sits between the rows around its branch.
    const above = ids[gap === from ? from - 1 : gap - 1];
    const below = ids[gap === from ? from + span : gap];
    const {indentPerLevel} = tree;
    let drop: {id: string | number; instruction: Instruction} | null = null;

    if (below !== undefined && tree.getLevel(below) === level) {
      drop = {
        id: below,
        instruction: {
          type: 'reorder-above',
          currentLevel: level - 1,
          indentPerLevel,
        },
      };
    } else if (above !== undefined) {
      const aboveLevel = tree.getLevel(above);
      const currentLevel = aboveLevel - 1;
      drop = {
        id: above,
        instruction:
          level === aboveLevel + 1
            ? {type: 'make-child', currentLevel, indentPerLevel}
            : level === aboveLevel
              ? {type: 'reorder-below', currentLevel, indentPerLevel}
              : {
                  type: 'reparent',
                  currentLevel,
                  indentPerLevel,
                  desiredLevel: level - 1,
                },
      };
    }

    if (
      !drop ||
      tree.canDrop?.(source, drop.id) === false ||
      tree
        .blocked?.(source, drop.id)
        .includes(
          drop.instruction.type as Exclude<
            Instruction['type'],
            'instruction-blocked'
          >
        )
    ) {
      return null;
    }

    return {id: String(drop.id), instruction: drop.instruction};
  }

  /**
   * The levels the item at `from` can take in `gap`: from the level of the
   * row below it (so that row keeps its parent) to one below the row above.
   */
  function treeLevels(
    tree: DragTreeOptions,
    from: number,
    span: number,
    gap: number
  ): number[] {
    const ids = options.getItemIds();
    const above = ids[gap === from ? from - 1 : gap - 1];
    const below = ids[gap === from ? from + span : gap];
    const own = tree.getLevel(ids[from]!);
    const levels: number[] = [];

    for (
      let level = below === undefined ? 1 : tree.getLevel(below);
      level <= (above === undefined ? 1 : tree.getLevel(above) + 1);
      level++
    ) {
      // Staying put is always allowed.
      if (
        (gap === from && level === own) ||
        treeDrop(tree, from, span, gap, level)
      ) {
        levels.push(level);
      }
    }

    return levels;
  }

  function startKeyboardMove(move: KeyboardMoveOptions): void {
    session?.cancel();

    const {index, button, label} = move;
    const {tree} = options;
    const span = move.span ?? (tree ? treeSpan(tree, index) : 1);
    const source = options.getItemIds()[index]!;
    keyboardIndex.value = index;
    session = new ReorderSession({
      button,
      from: index,
      count: options.getItemIds().length,
      span,
      label,
      levels: tree && {
        from: tree.getLevel(source),
        at: (gap) => treeLevels(tree, index, span, gap),
      },
      announce: (message) => announce(message),
      onPreview: (gap, level) => {
        keyboardGap.value = gap;
        keyboardInstruction.value =
          tree && gap !== null && level !== undefined
            ? treeDrop(tree, index, span, gap, level)
            : null;
      },
      onCommit: (gap, level) => {
        committingKeyboardMove = true;

        try {
          if (move.onCommit) {
            move.onCommit(gap);
          } else if (tree) {
            const drop =
              level === undefined
                ? null
                : treeDrop(tree, index, span, gap, level);

            if (drop) {
              tree.onDrop(source, drop.id, drop.instruction);
            }
          } else {
            options.onReorder?.(index, gap > index ? gap - 1 : gap);
          }
        } finally {
          committingKeyboardMove = false;
        }
      },
      onEnd: () => {
        keyboardIndex.value = null;
        keyboardGap.value = null;
        keyboardInstruction.value = null;
        session = null;
      },
    });
    session.start();
  }

  onUnmounted(() => session?.cancel());

  function getDraggingIndex(): number {
    if (keyboardIndex.value !== null) {
      return keyboardIndex.value;
    }

    return options
      .getItemIds()
      .findIndex((id) => engine.getDragState(id).type !== 'idle');
  }

  function getDropIndex(): number | null {
    return keyboardIndex.value !== null
      ? keyboardGap.value
      : engine.getDropIndex();
  }

  function getDragState(id: string | number): DragState {
    const index = keyboardIndex.value;

    if (index !== null && String(options.getItemIds()[index]) === String(id)) {
      const rect =
        itemEls.get(String(id))?.getBoundingClientRect() ?? new DOMRect();

      return {type: 'is-dragging', rect};
    }

    return engine.getDragState(id);
  }

  function getDropEdge(id: string | number): 'top' | 'bottom' | null {
    const gap = getDropIndex();
    const from = getDraggingIndex();

    if (gap === null || gap === from || gap === from + 1) {
      return null;
    }

    const ids = options.getItemIds();
    const index = ids.findIndex((itemId) => String(itemId) === String(id));

    if (index === -1) {
      return null;
    }

    if (gap === index) {
      return 'top';
    }

    return gap === ids.length && index === ids.length - 1 ? 'bottom' : null;
  }

  function getPosition(index: number): ReorderPosition {
    const count = options.getItemIds().length;

    if (count === 1) {
      return 'only';
    }

    if (index === 0) {
      return 'first';
    }

    return index === count - 1 ? 'last' : 'middle';
  }

  return {
    setItemRef: (el, id) => setRef(itemEls, el, id),
    setHandleRef: (el, id) => setRef(handleEls, el, id),
    getDragState,
    getDraggingIndex,
    getDropIndex,
    getDropIntoId: engine.getDropIntoId,
    getDropEdge,
    getPosition,
    getInstruction: (id) =>
      keyboardIndex.value === null
        ? engine.getInstruction(id)
        : keyboardInstruction.value?.id === String(id)
          ? keyboardInstruction.value.instruction
          : null,
    startKeyboardMove,
    isKeyboardMove: () =>
      keyboardIndex.value !== null || committingKeyboardMove,
  };
}
