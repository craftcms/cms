import {actionClient, type ElementInfo} from '@craftcms/ui';
import {computed, watch} from 'vue';
import {
  type ContentIndexData,
  type ElementIndexRow,
} from '@/modules/elements/index/composables/useContentIndexData';
import {useDetachedElementIndex} from '@/modules/elements/index/composables/useDetachedElementIndex';
import {
  ancestorIndexes,
  descendantIndexes,
  idsWithinBranchLimit,
} from '@/modules/elements/index/composables/useElementIndexStructure';
import {isInteractiveClick} from '@/common/utils/dom';
import type {ElementIndexItemBehavior} from '@/modules/elements/types/item-behavior';
import type {ActionItemButton} from '@/common/types';

type Row = ElementIndexRow;

/** A step of `ModalIndexViewModel::folderBreadcrumbs()`. */
export interface FolderCrumb {
  label: string;
  folderId: number;
  url: string | null;
}

/** The extras `ModalIndexViewModel` adds to the shared index payload. */
type ModalIndexData = ContentIndexData & {
  folderBreadcrumbs?: FolderCrumb[];
  folderActions?: ActionItemButton[];
  canSearchSubfolders?: boolean;
  includeSubfolders?: boolean;
};

/** The row keys folder handling reads; `ElementIndex` hands behaviors bare items. */
interface IndexItem {
  id: string | number;
  isFolder?: unknown;
  folderId?: unknown;
}

/** Whether a click should go where the link says — a new tab, say. */
export function isModifiedClick(event: MouseEvent): boolean {
  return (
    event.button !== 0 ||
    event.altKey ||
    event.ctrlKey ||
    event.metaKey ||
    event.shiftKey
  );
}

/**
 * What the modal hands back for each selected row.
 *
 * An alias of the core's `ElementInfo` rather than a second declaration of the
 * same shape — the controller, the web component and this composable all have to
 * agree on it, and two copies would drift.
 */
export type SelectedElement = ElementInfo;

/**
 * The selection metadata `ModalIndexViewModel::extraRowData()` nests on each row.
 *
 * Nested, not merged: the rest of a row is rendered column HTML keyed by
 * attribute, and a flat merge let a column overwrite anything sharing its name —
 * `status` arrived as a `<craft-badge>` element rather than `"pending"`. Reading
 * one key also means no whitelist to keep in step with the server.
 */
function elementInfo(row: Row): Record<string, unknown> {
  return (row.elementInfo as Record<string, unknown> | undefined) ?? {};
}

interface Options {
  /** The `element-selector-modals/body` action path. */
  action: string;
  /** The payload the modal opened with, so the first render needs no request. */
  initial: ContentIndexData;
  /** Params identifying the index — element type, sources, criteria, condition. */
  params: Record<string, unknown>;
  /** Element ids that can't be selected (already related, self-relation). */
  disabledElementIds?: () => number[];
  /**
   * How many structure branches the selection may span, for relation fields
   * that maintain hierarchy. Once it's reached, rows that would start another
   * branch can't be selected, while rows along the selected branches can.
   */
  branchLimit?: () => number | null;
  /** Whether more than one element can be selected. Defaults to `true`. */
  multiSelect?: boolean;
  /** Elements already related that count toward `branchLimit`. */
  branchElementIds?: () => number[];
  /**
   * Selects each selected row's ancestors along with it, and deselects a
   * row's descendants along with it, for relation fields that maintain
   * hierarchy, which relate an element's ancestors too.
   */
  selectAncestors?: () => boolean;
  /**
   * Picks folders rather than elements, for the folder picker: folder rows
   * become selectable (bar `disabledFolderIds`), one at a time, and still open
   * from their title link or Enter.
   */
  selectFolders?: boolean;
  disabledFolderIds?: () => number[];
  /** Lists elements without selecting them, to embed the index in a screen. */
  readOnly?: boolean;
  /** Keeps this index's view mode, columns and sort apart from other indexes of its element type. */
  storageKey?: string;
  /** Called when a request for the index fails, instead of the failure going unhandled. */
  onError?: (cause: unknown) => void;
}

/** Adds modal fetching and selection rules to the shared detached index. */
export function useModalElementIndex(options: Options) {
  const disabledIds = computed(
    () => new Set(options.disabledElementIds?.() ?? [])
  );
  const disabledFolderIds = computed(
    () => new Set(options.disabledFolderIds?.() ?? [])
  );
  const selectFolders = options.selectFolders ?? false;
  /**
   * The listing's rows once the index exists, or `null` when they aren't in
   * tree order, such as a flat view or search results, which can't show which
   * rows share a branch.
   */
  const treeRows = computed((): Row[] | null => {
    const {view} = index;

    return !selectFolders &&
      view.mode.value === 'structure' &&
      view.elementIndex.source?.structureId != null &&
      !(index.payload.value as ModalIndexData).search
      ? view.data.value
      : null;
  });
  /** The rows to measure branches against, or `null` without a branch limit. */
  const branchRows = computed((): Row[] | null =>
    options.branchLimit?.() ? treeRows.value : null
  );

  /**
   * The selection with `extra` and the related elements counted toward the
   * branch limit. Picking one row at a time replaces the selection, so it
   * doesn't count then.
   */
  function branchIds(extra: Array<string | number> = []): Set<string> {
    const multi = !selectFolders && (options.multiSelect ?? true);

    return new Set(
      [
        ...(multi ? index.view.selection.selectedIds.value : []),
        ...(options.branchElementIds?.() ?? []),
        ...extra,
      ].map(String)
    );
  }

  /**
   * Whether `row` can be selected within the branch limit: it's already
   * selected, so it can be deselected, or selecting it starts no branch past
   * the limit.
   */
  function fitsBranchLimit(row: Row): boolean {
    const rows = branchRows.value;

    if (!rows || branchIds().has(String(row.id))) {
      return true;
    }

    const ids = branchIds([row.id]);

    return (
      idsWithinBranchLimit(rows, ids, options.branchLimit!()!).length ===
      rows.filter((r) => ids.has(String(r.id))).length
    );
  }
  function canSelect(row: Row): boolean {
    return (
      !options.readOnly &&
      (selectFolders
        ? Boolean(row.isFolder) &&
          !disabledFolderIds.value.has(Number(row.folderId))
        : !row.isFolder &&
          !disabledIds.value.has(Number(row.id)) &&
          fitsBranchLimit(row))
    );
  }

  // The folder the modal opened in, such as an Assets field's upload location,
  // is where it starts rather than where it stays: it seeds the query that
  // switching sources and opening folders update.
  const {folderId, ...params} = options.params;
  const index = useDetachedElementIndex({
    initial: options.initial,
    initialQuery:
      folderId === undefined || folderId === null
        ? {}
        : {folderId: Number(folderId)},
    fetch: async (query) => {
      const {data} = await actionClient.post(options.action, {
        ...params,
        ...query,
      });

      return data.props as ContentIndexData;
    },
    readOnly: options.readOnly,
    storageKey: options.storageKey,
    onError: options.onError,
    enableRowSelection: canSelect,
    // A move has one destination, and so does a replacement or a field's last
    // free slot.
    multiSelect: !selectFolders && (options.multiSelect ?? true),
    structure: true,
    // Choosing a parent relates only the parent.
    selectDescendants: false,
  });
  // Brings back the view mode, columns and sort this index last used, which
  // the server can't know when it renders the first payload.
  index.restore();

  const {table} = index.view;

  // Keeps the selection to what the field will get, so the modal shows it:
  //
  // - With `selectAncestors`, a row brings its ancestors along, as the server
  //   adds them, and deselecting a row deselects its descendants, which would
  //   bring it straight back.
  // - Selecting several rows at once, as select-all and Shift-click ranges do,
  //   checks each row against the selection before it, so it can go over the
  //   branch limit. Deselect the newest rows in tree order until it fits,
  //   keeping the related elements' branches.
  watch(index.view.selection.selectedIds, (selectedIds, previousIds = []) => {
    const rows = treeRows.value;

    if (!rows) {
      return;
    }

    const selected = new Set(selectedIds.map(String));
    const next = new Set(selected);

    if (options.selectAncestors?.()) {
      // Only unchecking a row takes its descendants with it. A plain click
      // moves the anchor to the row it toggles, while a Shift-click range
      // keeps it put and swaps the selection for the range, dropping
      // ancestors the range doesn't cover; those come back below.
      const {anchorIndex} = index.view.selection;
      const anchorId =
        anchorIndex.value === null
          ? null
          : table.getRowModel().rows[anchorIndex.value]?.original.id;
      const deselected = new Set(
        previousIds
          .map(String)
          .filter((id) => !selected.has(id) && id === String(anchorId))
      );
      // Structure bounds decide ancestry when rows have them, as rows a
      // condition hides leave gaps that levels alone can't account for.
      const hasBounds = rows.every((r) => r.lft != null && r.rgt != null);
      const contains = (outer: Row, inner: Row) =>
        outer.lft! < inner.lft! && inner.rgt! < outer.rgt!;
      const descendants = (i: number): Row[] =>
        hasBounds
          ? rows.filter((r) => contains(rows[i]!, r))
          : descendantIndexes(rows, i).map((d) => rows[d]!);
      const ancestors = (i: number): Row[] =>
        hasBounds
          ? rows.filter((r) => contains(r, rows[i]!))
          : ancestorIndexes(rows, i).map((a) => rows[a]!);

      rows.forEach((row, i) => {
        if (deselected.has(String(row.id))) {
          for (const descendant of descendants(i)) {
            next.delete(String(descendant.id));
          }
        }
      });
      rows.forEach((row, i) => {
        if (next.has(String(row.id))) {
          for (const ancestor of ancestors(i)) {
            // An ancestor already related stays as it is.
            if (!disabledIds.value.has(Number(ancestor.id))) {
              next.add(String(ancestor.id));
            }
          }
        }
      });
    }

    if (branchRows.value) {
      const limit = options.branchLimit!()!;
      const ids = branchIds();

      // Measure the selection as it's about to be, not as it was.
      for (const id of selected) {
        if (!next.has(id)) {
          ids.delete(id);
        }
      }
      for (const id of next) {
        ids.add(id);
      }

      const fits = () =>
        idsWithinBranchLimit(rows, ids, limit).length ===
        rows.filter((row) => ids.has(String(row.id))).length;

      for (let i = rows.length - 1; i >= 0 && !fits(); i--) {
        const id = String(rows[i]!.id);

        if (next.has(id)) {
          ids.delete(id);
          next.delete(id);
        }
      }
    }

    const added = [...next].filter((id) => !selected.has(id));
    const dropped = [...selected].filter((id) => !next.has(id));

    if (added.length || dropped.length) {
      table.setRowSelection((current) => {
        const updated = {...current};

        for (const id of dropped) {
          delete updated[id];
        }
        for (const id of added) {
          updated[id] = true;
        }

        return updated;
      });
    }
  });

  /** The trail from the volume root to the folder on screen, for assets. */
  const folderBreadcrumbs = computed(
    () => (index.payload.value as ModalIndexData).folderBreadcrumbs ?? []
  );

  /** The buttons plugins add for the folder on screen. */
  const folderActions = computed(
    () => (index.payload.value as ModalIndexData).folderActions ?? []
  );

  /**
   * Whether a search or filters on screen could reach into the subfolders of
   * the folder being listed, as the assets index offers.
   */
  const canSearchSubfolders = computed(() =>
    Boolean((index.payload.value as ModalIndexData).canSearchSubfolders)
  );

  const includeSubfolders = computed(() =>
    Boolean((index.payload.value as ModalIndexData).includeSubfolders)
  );

  function setIncludeSubfolders(include: boolean): void {
    index.visitor.merge(
      {includeSubfolders: include ? 1 : undefined},
      {resetPage: true}
    );
  }

  /**
   * Lists a folder's contents in place of the current listing.
   *
   * The selection is cleared first, like on a source switch: it belongs to the
   * listing it was made in.
   */
  function openFolder(folderId: number): void {
    index.clearSelection();
    index.visitor.merge({folderId}, {resetPage: true});
  }

  /**
   * Leaves any open folder, so switching volumes lands on the new volume's
   * root rather than a folder id it doesn't have — and choosing the current
   * volume again goes back up to its root.
   */
  function changeSource(key: string): void {
    if (
      key === index.view.elementIndex.source?.key &&
      index.visitor.query.value.folderId === undefined
    ) {
      return;
    }

    index.clearSelection();
    index.visitor.merge(
      {source: key, folderId: undefined, viewMode: index.view.mode.value},
      {resetPage: true}
    );
  }

  /**
   * A folder opens from its title link, or Enter. Its title is a real link, so
   * a modified click still opens it in a new tab. Folders can't be selected,
   * so a click anywhere else on one does nothing — except when picking
   * folders, where it (and Space) selects the folder as any row would.
   */
  const itemBehavior: ElementIndexItemBehavior<IndexItem> = {
    attrs(row) {
      const attrs: Record<string, string> = {};

      if (row.isFolder) {
        attrs['data-is-folder'] = '';
      }

      // Faded, so they stand apart from the rows that can be chosen. Folders
      // that open rather than get chosen aren't.
      if (
        !options.readOnly &&
        (selectFolders || !row.isFolder) &&
        !canSelect(row as Row)
      ) {
        attrs['data-unselectable'] = '';
      }

      return Object.keys(attrs).length ? attrs : undefined;
    },
    onClick(row, event) {
      if (!row.isFolder || typeof row.folderId !== 'number') {
        return false;
      }

      const target = event.target instanceof Element ? event.target : null;

      if (target?.closest('a[data-folder-link]')) {
        if (!isModifiedClick(event)) {
          event.preventDefault();
          openFolder(row.folderId);
        }

        return true;
      }

      return !selectFolders;
    },
    /**
     * Double-clicking a folder opens it. Double-clicking anything selectable
     * makes sure it's selected — its two clicks toggled it on and back off —
     * then lets the event through, so the picker chooses it. Anything else,
     * including a double-click on a control inside an item, is consumed.
     */
    onDblClick(row, event) {
      if (isInteractiveClick(event, event.currentTarget)) {
        return true;
      }

      if (row.isFolder && typeof row.folderId === 'number') {
        event.preventDefault();
        openFolder(row.folderId);

        return true;
      }

      const tableRow = table
        .getRowModel()
        .rows.find(({original}) => original.id === row.id);

      if (!tableRow?.getCanSelect()) {
        return true;
      }

      index.view.selection.selectRow(tableRow, {checked: true});

      return false;
    },
    onKeydown(row, event) {
      if (!row.isFolder || typeof row.folderId !== 'number') {
        return false;
      }

      if (event.key === 'Enter') {
        event.preventDefault();
        openFolder(row.folderId);

        return true;
      }

      // Space would select it, but folders can't be selected — unless that's
      // what's being picked.
      return event.key === ' ' && !selectFolders;
    },
  };

  /**
   * The selected rows, in the shape the relation field expects.
   *
   * Mirrors what `Craft.getElementInfo()` read off each chip's data attributes,
   * because `onModalSelect` and `app/render-elements` both consume it.
   */
  const selectedElements = computed<SelectedElement[]>(() =>
    index.view.selection.selectedRows.value.map((original) => {
      const info = elementInfo(original);

      return {
        // Type-specific extras first — `kind`/`alt` for assets, `folderId` for
        // folders — so the named keys below always win.
        ...info,
        // A folder row's own id is `folder:{id}`, not a number.
        ...(original.isFolder ? {folderId: Number(original.folderId)} : {}),
        id: Number(original.isFolder ? original.folderId : original.id),
        siteId: info.siteId != null ? Number(info.siteId) : null,
        label:
          typeof info.label === 'string' || typeof info.label === 'number'
            ? String(info.label)
            : String(original.id),
        status: (info.status as string | null) ?? null,
        url: (info.url as string | null) ?? null,
        hasThumb: Boolean(info.hasThumb),
      };
    })
  );

  const hasSelection = computed(() => selectedElements.value.length > 0);

  /**
   * The source being switched to, as soon as it's chosen, rather than once its
   * listing has loaded, so the sidebar responds to the click right away. A
   * failed load puts the query back, and this with it.
   */
  const activeSourceKey = computed(() => {
    const key = index.visitor.query.value.source;

    return typeof key === 'string' ? key : index.view.elementIndex.source?.key;
  });

  return {
    ...index,
    changeSource,
    canSearchSubfolders,
    includeSubfolders,
    setIncludeSubfolders,
    folderBreadcrumbs,
    folderActions,
    openFolder,
    itemBehavior,
    selectedElements,
    hasSelection,
    activeSourceKey,
  };
}
