import type {Instruction} from '@atlaskit/pragmatic-drag-and-drop-hitbox/tree-item';
import {useDragAndDrop} from '@/common/composables/useDragAndDrop';
import {
  descendantIndexes,
  type StructureMove,
  type StructureRow,
} from '@/modules/elements/index/composables/useElementIndexStructure';

/** Matches the per-level indentation the table renders. */
export const STRUCTURE_INDENT = 44;

export type StructureDropType = Exclude<
  Instruction['type'],
  'instruction-blocked'
>;

export interface UseStructureDragOptions {
  /** The rendered rows, in tree order. */
  getRows: () => ReadonlyArray<StructureRow>;
  enabled: () => boolean;
  /** `announced` is true when a keyboard move has announced the drop. */
  onMove: (
    sourceId: string | number,
    move: StructureMove,
    announced: boolean
  ) => void;
  /** Drop types to refuse for a source over a target (e.g. past `maxLevels`). */
  blockedDrops?: (
    sourceId: string | number,
    targetId: string | number
  ) => Array<StructureDropType>;
}

/**
 * Tree drag-and-drop for structure rows, through `useDragAndDrop`'s `tree`
 * option: dropping on a row's upper or lower edge places the dragged branch
 * before or after it, its middle makes it the first child, and dragging left
 * past the last row of a group moves it out to an ancestor's level.
 *
 * Levels are measured from each row's title wrapper (where indentation
 * starts), not the row, which also holds the handle/toggle/checkbox columns.
 */
export function useStructureDrag(options: UseStructureDragOptions) {
  const levelOf = (row: StructureRow) => row.level ?? 1;

  function rowIndex(id: string | number): number {
    return options.getRows().findIndex((row) => String(row.id) === String(id));
  }

  /** Whether `targetId` is the dragged row or somewhere in its branch. */
  function isInBranch(sourceId: string, targetId: string): boolean {
    const rows = options.getRows();
    const index = rowIndex(sourceId);

    return (
      index !== -1 &&
      [index, ...descendantIndexes(rows, index)].some(
        (i) => String(rows[i]!.id) === targetId
      )
    );
  }

  function toMove(
    instruction: Instruction,
    targetId: string
  ): StructureMove | null {
    switch (instruction.type) {
      case 'reorder-above':
        return {type: 'before', targetId};
      case 'reorder-below':
        return {type: 'after', targetId};
      case 'make-child':
        return {type: 'child', targetId};
      case 'reparent':
        return {
          type: 'reparent',
          targetId,
          level: instruction.desiredLevel + 1,
        };
      default:
        return null;
    }
  }

  const drag = useDragAndDrop({
    getItemIds: () => options.getRows().map((row) => String(row.id)),
    enabled: options.enabled,
    tree: {
      getLevel: (id) => {
        const row = options.getRows()[rowIndex(id)];

        return row ? levelOf(row) : 1;
      },
      indentPerLevel: STRUCTURE_INDENT,
      getIndentElement: (row) =>
        row.querySelector('.cp-table-structure') ?? row,
      canDrop: (sourceId, targetId) =>
        !isInBranch(String(sourceId), String(targetId)),
      blocked: (sourceId, targetId) =>
        options.blockedDrops?.(String(sourceId), String(targetId)) ?? [],
      onDrop: (sourceId, targetId, instruction) => {
        const move = toMove(instruction, String(targetId));

        if (move) {
          options.onMove(String(sourceId), move, drag.isKeyboardMove());
        }
      },
    },
  });

  /** The drop instruction currently showing on a row, if any. */
  function instructionFor(id: string | number): Instruction | null {
    const instruction = drag.getInstruction(id);

    return instruction?.type === 'instruction-blocked' ? null : instruction;
  }

  function isDragging(id: string | number): boolean {
    return drag.getDragState(id).type !== 'idle';
  }

  return {
    setRowRef: drag.setItemRef,
    setHandleRef: drag.setHandleRef,
    instructionFor,
    isDragging,
    startKeyboardMove: drag.startKeyboardMove,
  };
}
