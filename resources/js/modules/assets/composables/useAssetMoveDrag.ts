import {
  draggable,
  dropTargetForElements,
  monitorForElements,
} from '@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter';
import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
import {create, isHttpError, t} from '@craftcms/ui';
import {nextTick, onBeforeUnmount, onMounted, ref} from 'vue';
import {
  type AssetMoveConflict,
  type ConflictResolution,
  type FolderConflictResolution,
  type MovedAssetsResult,
  type MoveFoldersResult,
  getMoveInfo,
  isLargeMove,
  moveAssets,
  moveFolders,
} from '@/modules/assets/assetMover';
import type {ElementIndexOperations} from '@/modules/elements/index/types/model';
import {showError, showNotice} from '@/modules/messages/messages';
import {setDragPreview} from '@/common/utils/drag-preview';

/** A pending filename-conflict prompt awaiting the user's choice. */
export interface AssetMoveConflictPrompt {
  conflict: AssetMoveConflict;
  resolve: (choice: ConflictResolution) => void;
}

export interface FolderMoveConflictPrompt {
  message: string;
  resolve: (choice: FolderConflictResolution) => void;
}

/** Where each moved item came from, so the move can be undone. */
interface MoveOrigins {
  /** Asset ID → the folder it was in. */
  assetFolderIds: Map<number, number>;
  /** Folder ID → the folder it was in. */
  folderParentIds: Map<number, number>;
}

interface UndoableMove {
  assets: Array<{assetId: number; folderId: number}>;
  folders: Array<{folderId: number; parentId: number}>;
}

interface Notice {
  close?: () => void;
}

/** Elements within a row that a drag can't start from. */
const NOT_DRAGGABLE =
  'a[href], input, textarea, button, select, .btn, [role="button"], [role="link"], [role="checkbox"], craft-button, craft-checkbox, craft-action-menu';

/** Marks this drag's data, so other drags' targets ignore it. */
const DRAG_TYPE = 'asset-move';

/**
 * Drag-and-drop moving of assets into folders, ported from Craft 5's
 * `AssetIndex.itemDrag` onto pragmatic drag-and-drop.
 *
 * Asset and folder rows are draggable, and a drag carries the grabbed row
 * along with the rest of the selection, which stays faded in place. Folders
 * (sidebar sources, breadcrumbs, and folder rows in the listing, marked
 * `[data-folder-drop-target][data-can-move-to]`) are drop targets, filled
 * while the pointer is over one. Folders move first, followed by assets, with
 * the appropriate conflict prompt for each. Escape cancels the drag.
 *
 * The conflict prompt is surfaced as reactive state (`conflictPrompt`) so the
 * page can render a dialog; `resolveConflictChoice` settles it.
 */
export function useAssetMoveDrag(index: ElementIndexOperations) {
  function onActionPerformed(): void {
    index.clearSelection();
    void index.refresh();
  }

  let cleanups: Array<() => void> = [];
  let monitorCleanup: (() => void) | null = null;
  let dragging = false;
  /** What the last press landed on, since `canDrag` doesn't get the event. */
  let pressed: Element | null = null;
  /** The rows the current drag carries. */
  let draggees: HTMLElement[] = [];

  // The row selection as it was when the current drag began, captured before the
  // grab force-selects the dragged row. Restored on drop so a row that wasn't
  // already selected doesn't stay checked (a pre-selected group survives).
  let restoreSelection = () => {};

  // The notice of the last move, while it still offers to undo it. A new move
  // closes it, so Undo only ever reverts the latest move.
  let undoNotice: Notice | null = null;

  const conflictPrompt = ref<AssetMoveConflictPrompt | null>(null);
  const folderConflictPrompt = ref<FolderMoveConflictPrompt | null>(null);

  function selectedMoveIds(): {assetIds: number[]; folderIds: number[]} {
    const selection = Object.fromEntries(
      index.view.selection.selectedIds.value.map((id) => [String(id), true])
    );
    const assetIds: number[] = [];
    const folderIds: number[] = [];

    for (const [id, selected] of Object.entries(selection)) {
      if (!selected) continue;

      const folderId = /^folder:(\d+)$/.exec(id)?.[1];
      if (folderId) {
        folderIds.push(Number(folderId));
      } else if (Number.isFinite(Number(id))) {
        assetIds.push(Number(id));
      }
    }

    return {assetIds, folderIds};
  }

  function resolveConflict(
    conflict: AssetMoveConflict
  ): Promise<ConflictResolution> {
    return new Promise((resolve) => {
      conflictPrompt.value = {conflict, resolve};
    });
  }

  function resolveConflictChoice(choice: ConflictResolution) {
    conflictPrompt.value?.resolve(choice);
    conflictPrompt.value = null;
  }

  function resolveFolderConflict(
    message: string
  ): Promise<FolderConflictResolution> {
    return new Promise((resolve) => {
      folderConflictPrompt.value = {message, resolve};
    });
  }

  function resolveFolderConflictChoice(choice: FolderConflictResolution) {
    folderConflictPrompt.value?.resolve(choice);
    folderConflictPrompt.value = null;
  }

  function movableRows(): HTMLElement[] {
    return Array.from(
      document.querySelectorAll<HTMLElement>(
        '.element-index__body [data-movable-item]'
      )
    );
  }

  function selectedElements(): HTMLElement[] {
    const selection = Object.fromEntries(
      index.view.selection.selectedIds.value.map((id) => [String(id), true])
    );

    return Object.entries(selection)
      .filter(([, selected]) => selected)
      .map(([id]) =>
        document.querySelector<HTMLElement>(
          `.element-index__body [data-movable-item][data-row-id="${id}"]`
        )
      )
      .filter((el): el is HTMLElement => el !== null);
  }

  /** Folders the selection can't move into: its own, and the current one. */
  function disabledFolderIds(): number[] {
    const {folderIds} = selectedMoveIds();
    const currentFolderId = Number(
      document.querySelector<HTMLElement>('[data-current-folder-id]')?.dataset
        .currentFolderId
    );
    return Number.isFinite(currentFolderId)
      ? [...folderIds, currentFolderId]
      : folderIds;
  }

  function rowFolderId(id: string, key: string): number | null {
    const value = Number(index.findRow(id)?.[key]);
    return Number.isFinite(value) ? value : null;
  }

  /** Reads where each item is, before the move refreshes the listing. */
  function moveOrigins(assetIds: number[], folderIds: number[]): MoveOrigins {
    const assetFolderIds = new Map<number, number>();
    const folderParentIds = new Map<number, number>();

    for (const assetId of assetIds) {
      const folderId = rowFolderId(String(assetId), 'folderId');
      if (folderId !== null) assetFolderIds.set(assetId, folderId);
    }

    for (const folderId of folderIds) {
      const parentId = rowFolderId(`folder:${folderId}`, 'parentFolderId');
      if (parentId !== null) folderParentIds.set(folderId, parentId);
    }

    return {assetFolderIds, folderParentIds};
  }

  /**
   * What undoing a move takes, or null when it can't be undone: a resolved
   * conflict renamed or replaced something, or an item's origin is unknown.
   */
  function undoableMove(
    origins: MoveOrigins,
    folderResult: MoveFoldersResult,
    assetResult: MovedAssetsResult
  ): UndoableMove | null {
    if (
      folderResult.conflictedCount ||
      assetResult.conflictedCount ||
      folderResult.movedFolders.length !== folderResult.movedCount
    ) {
      return null;
    }

    const move: UndoableMove = {folders: [], assets: []};

    for (const {folderId, newFolderId} of folderResult.movedFolders) {
      const parentId = origins.folderParentIds.get(folderId);
      if (parentId === undefined) return null;
      move.folders.push({folderId: newFolderId, parentId});
    }

    for (const assetId of assetResult.movedAssetIds) {
      const folderId = origins.assetFolderIds.get(assetId);
      if (folderId === undefined) return null;
      move.assets.push({assetId, folderId});
    }

    return move;
  }

  function groupBy<T>(
    items: T[],
    key: (item: T) => number,
    id: (item: T) => number
  ): Map<number, number[]> {
    const groups = new Map<number, number[]>();
    for (const item of items) {
      const ids = groups.get(key(item)) ?? [];
      ids.push(id(item));
      groups.set(key(item), ids);
    }
    return groups;
  }

  function closeUndoNotice() {
    undoNotice?.close?.();
    undoNotice = null;
  }

  async function undoMove(move: UndoableMove) {
    let movedCount = 0;

    try {
      for (const [parentId, folderIds] of groupBy(
        move.folders,
        (folder) => folder.parentId,
        (folder) => folder.folderId
      )) {
        movedCount += (
          await moveFolders(folderIds, parentId, resolveFolderConflict)
        ).movedCount;
      }

      for (const [folderId, assetIds] of groupBy(
        move.assets,
        (asset) => asset.folderId,
        (asset) => asset.assetId
      )) {
        movedCount += (await moveAssets(assetIds, folderId, resolveConflict))
          .movedCount;
      }
    } catch (e) {
      showError(t('Couldn’t move the selected items.'));
      throw e;
    } finally {
      if (movedCount > 0) {
        onActionPerformed();
      }
    }

    if (movedCount > 0) {
      showNotice(t('Move reverted.'));
    }
  }

  function showMovedNotice(movedCount: number, move: UndoableMove | null) {
    const message = t('{num, plural, =1{Item} other{Items}} moved.', {
      num: movedCount,
    });

    if (!move) {
      showNotice(message);
      return;
    }

    const undoButton = create('craft-button', {type: 'button'}, t('Undo'));
    const notice = (showNotice(message, {
      details: undoButton,
    }) ?? null) as Notice | null;
    undoNotice = notice;

    const dismiss = () => {
      notice?.close?.();
      if (undoNotice === notice) {
        undoNotice = null;
      }
    };

    undoButton.addEventListener('click', async () => {
      if (undoButton.loading) {
        return;
      }

      if (
        !(await confirmInDialog({
          label: t('Undo move'),
          message: t('Are you sure you want to undo the move?'),
          confirmLabel: t('Undo'),
          variant: 'primary',
        }))
      ) {
        dismiss();
        return;
      }

      undoButton.loading = true;
      try {
        await undoMove(move);
      } finally {
        undoButton.loading = false;
        dismiss();
      }
    });
  }

  /**
   * Moves the items into a folder, and returns how many were moved. Moves
   * that are large or that needed a conflict resolved can't be undone.
   */
  async function performMove(
    targetFolderId: number,
    assetIds: number[],
    folderIds: number[]
  ): Promise<number> {
    if (!assetIds.length && !folderIds.length) {
      return 0;
    }

    closeUndoNotice();

    let largeMove: boolean;
    try {
      largeMove = isLargeMove(await getMoveInfo(folderIds, assetIds));
    } catch (e) {
      const message = isHttpError<{message?: string}>(e)
        ? e.response?.data?.message
        : undefined;
      showError(message ?? t('A server error occurred.'));
      return 0;
    }

    if (
      largeMove &&
      !(await confirmInDialog({
        label: t('Move items'),
        message: t('Are you sure you want to move the selected items?'),
        confirmLabel: t('Move'),
        variant: 'primary',
      }))
    ) {
      return 0;
    }

    const origins = moveOrigins(assetIds, folderIds);

    try {
      const folderResult = await moveFolders(
        folderIds,
        targetFolderId,
        resolveFolderConflict
      );
      const assetResult = await moveAssets(
        assetIds,
        targetFolderId,
        resolveConflict
      );
      const movedCount = folderResult.movedCount + assetResult.movedCount;
      if (movedCount > 0) {
        showMovedNotice(
          movedCount,
          largeMove ? null : undoableMove(origins, folderResult, assetResult)
        );
        onActionPerformed();
      }
      return movedCount;
    } catch (e) {
      const message = isHttpError<{message?: string}>(e)
        ? e.response?.data?.message
        : undefined;
      showError(message ?? t('Couldn’t move the selected items.'));
      throw e;
    }
  }

  function registerRow(row: HTMLElement): () => void {
    return draggable({
      element: row,
      canDrag: () => !pressed?.closest(NOT_DRAGGABLE),
      getInitialData: () => ({type: DRAG_TYPE, rowId: row.dataset.rowId}),
      onGenerateDragPreview: ({nativeSetDragImage, location}) =>
        setDragPreview(row, nativeSetDragImage, location.current.input, {
          magnetic: false,
        }),
    });
  }

  function registerTarget(target: HTMLElement): () => void {
    const folderId = Number(target.dataset.folderId);

    return dropTargetForElements({
      element: target,
      canDrop: ({source}) =>
        source.data.type === DRAG_TYPE &&
        Number.isFinite(folderId) &&
        !disabledFolderIds().includes(folderId),
      getData: () => ({folderId}),
      onDragEnter: () => target.classList.add('cp-drop-target'),
      onDragLeave: () => target.classList.remove('cp-drop-target'),
      onDrop: () => target.classList.remove('cp-drop-target'),
    });
  }

  function refreshItems() {
    cleanups.forEach((cleanup) => cleanup());
    cleanups = [
      ...movableRows().map(registerRow),
      ...Array.from(
        document.querySelectorAll<HTMLElement>(
          '[data-folder-drop-target][data-can-move-to]'
        ),
        registerTarget
      ),
    ];
  }

  function onPointerDown(ev: PointerEvent) {
    pressed = ev.target instanceof Element ? ev.target : null;
  }

  /**
   * Force the grabbed row into the selection, and fade everything selected.
   * The pre-grab selection is kept, so the drop can put back a row that
   * wasn't part of it.
   */
  function onDragStart(rowId: unknown) {
    dragging = true;
    restoreSelection = index.captureSelection();
    const row = typeof rowId === 'string' ? index.findRow(rowId) : undefined;
    if (row) {
      index.view.selection.selection.select(row.id, true);
    }
    document.body.classList.add('dragging');
    // Once the rows show the new selection, since Vue replaces their classes.
    void nextTick(() => {
      if (!dragging) {
        return;
      }
      draggees = selectedElements();
      for (const draggee of draggees) {
        draggee.classList.add('cp-drag-source');
      }
    });
  }

  function onDrop(folderId: unknown) {
    dragging = false;
    document.body.classList.remove('dragging');
    for (const draggee of draggees) {
      draggee.classList.remove('cp-drag-source');
    }
    draggees = [];

    // Read what to move while the grab's force-selection is still applied,
    // then put the pre-drag selection back. A drag that's cancelled, or let
    // go outside a folder, moves nothing.
    const valid = typeof folderId === 'number';
    const {assetIds, folderIds} = valid
      ? selectedMoveIds()
      : {assetIds: [], folderIds: []};
    restoreSelection();

    // Rows the listing re-rendered during the drag.
    scheduleRefresh();

    if (valid) {
      void performMove(folderId, assetIds, folderIds);
    }
  }

  // The listing re-renders on its own schedule — Inertia partial reloads (after
  // a move), view-mode switches, folder navigation — and the new rows can paint
  // a tick after the reactive data settles. Rather than race Vue's flush, watch
  // the listing DOM directly and re-register whenever rows are added/removed.
  // Not during a drag, which would lose the drop targets' state.
  let observer: MutationObserver | null = null;
  let refreshScheduled = false;

  function scheduleRefresh() {
    if (refreshScheduled || dragging) {
      return;
    }
    refreshScheduled = true;
    requestAnimationFrame(() => {
      refreshScheduled = false;
      // Unless it was unmounted meanwhile.
      if (monitorCleanup) {
        refreshItems();
      }
    });
  }

  function observeListing() {
    const container = document.querySelector('.element-index') ?? document.body;
    observer = new MutationObserver(scheduleRefresh);
    observer.observe(container, {childList: true, subtree: true});
  }

  function setup() {
    document.addEventListener('pointerdown', onPointerDown, true);
    monitorCleanup = monitorForElements({
      canMonitor: ({source}) => source.data.type === DRAG_TYPE,
      onDragStart: ({source}) => onDragStart(source.data.rowId),
      onDrop: ({location}) =>
        onDrop(location.current.dropTargets[0]?.data.folderId),
    });

    refreshItems();
    observeListing();
  }

  onMounted(setup);

  onBeforeUnmount(() => {
    closeUndoNotice();
    document.removeEventListener('pointerdown', onPointerDown, true);
    observer?.disconnect();
    observer = null;
    monitorCleanup?.();
    monitorCleanup = null;
    cleanups.forEach((cleanup) => cleanup());
    cleanups = [];
  });

  return {
    conflictPrompt,
    resolveConflictChoice,
    folderConflictPrompt,
    resolveFolderConflictChoice,
    performMove,
  };
}
