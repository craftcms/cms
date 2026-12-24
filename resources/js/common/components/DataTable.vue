<script setup lang="ts" generic="TData extends Record<string, any>">
  import {
    type Column,
    FlexRender,
    type Row,
    type Table,
  } from '@tanstack/vue-table';
  import {
    type CraftTableFeatures,
    tableHeaderId,
  } from '@/common/table/craftTable';
  import {t} from '@craftcms/ui';
  import type CraftSpinner from '@craftcms/ui/components/spinner/spinner';
  import {
    computed,
    type HTMLAttributes,
    nextTick,
    ref,
    useId,
    useSlots,
    useTemplateRef,
    watch,
  } from 'vue';
  import type {TableRowSelection} from '@/common/composables/useTableRowSelection';
  import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
  import {useDragAndDrop} from '@/common/composables/useDragAndDrop';
  import {
    TableAppearance,
    TableSpacing,
    type TableAppearanceValue,
    type TableSpacingValue,
  } from '@/common/types';
  import ColumnHeaderTitle from '@/common/components/ColumnHeaderTitle.vue';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import PlaceholderShape from '@/common/components/PlaceholderShape.vue';
  const props = withDefaults(
    defineProps<{
      table: Table<CraftTableFeatures, TData>;
      selection?: TableRowSelection<TData>;
      getRowLabel?: (row: TData) => string;
      rowBehavior?: {
        onClick?: (row: TData, event: MouseEvent) => boolean;
        onDblClick?: (row: TData, event: MouseEvent) => boolean;
        onKeydown?: (row: TData, event: KeyboardEvent) => boolean;
      };
      title?: string;
      reorderable?: boolean;
      /**
       * Whether a row can be moved. Rows that can't keep their place, with no
       * handle; keep them at the start or end of the table.
       */
      canReorderRow?: (row: TData) => boolean;
      /**
       * Disables selection, sorting and reordering while a request runs,
       * keeping the controls in place so the layout doesn't shift.
       */
      interactionsDisabled?: boolean;
      readOnly?: boolean;
      leadingColumnTracks?: string[];
      rowAttributes?: (row: Row<CraftTableFeatures, TData>) => HTMLAttributes;
      loading?: boolean;
      layout?: 'auto' | 'fixed';
      spacing?: TableSpacingValue;
      withBottomBorder?: boolean;
      /**
       * How the table meets its container. `flush` pads the start and end of
       * each row by `--cp-container-padding`, for a table that spans its
       * container's padding rather than sitting inside it. (A `raised` pane is
       * up to whatever contains the table; see `AdminTable`.)
       */
      appearance?: Exclude<TableAppearanceValue, 'raised'>;
      /**
       * Whether to render a row when there are no rows to show. Turn it off
       * when the empty state is shown outside the table instead, so the empty
       * row doesn't add height above it.
       */
      emptyRow?: boolean;
      /**
       * How many placeholder rows to draw in place of the rows, under the real
       * headers, such as while they load. Takes the place of the loading
       * spinner. Their cells come from the `placeholder-cell` slot, or else a
       * line of text.
       */
      placeholderRows?: number;
      /**
       * Whether columns follow their `meta.align`. Turn it off while the cells
       * hold inputs, which keep their own layout.
       */
      alignColumns?: boolean;
    }>(),

    {
      reorderable: false,
      interactionsDisabled: false,
      readOnly: false,
      leadingColumnTracks: () => [],
      loading: false,
      layout: 'auto',
      withBottomBorder: true,
      appearance: TableAppearance.Plain,
      emptyRow: true,
      placeholderRows: 0,
      alignColumns: true,
    }
  );

  const emit = defineEmits<{
    /**
     * `announced` is true when a keyboard move has already announced the
     * drop, so the listener needn't announce the save as well.
     */
    reorder: [startIndex: number, finishIndex: number, announced: boolean];
    rowClick: [row: Row<CraftTableFeatures, TData>, event: MouseEvent];
    rowKeydown: [
      row: Row<CraftTableFeatures, TData>,
      index: number,
      event: KeyboardEvent,
    ];
    rowRef: [element: Element | null, row: Row<CraftTableFeatures, TData>];
  }>();

  const selectable = computed(
    () => props.selection?.selection.enabled.value ?? false
  );
  const readOnly = computed(
    () => props.readOnly || !!props.selection?.readOnly.value
  );
  const selectionDisabled = computed(
    () => readOnly.value || props.interactionsDisabled || props.loading
  );
  const leadingColumnTracks = computed(() => [
    ...props.leadingColumnTracks,
    ...(selectable.value ? ['44px'] : []),
  ]);
  const pendingShiftKey = ref(false);

  function rowLabel(row: Row<CraftTableFeatures, TData>): string {
    return (
      props.getRowLabel?.(row.original) ??
      String(row.original.label ?? row.original.name ?? row.original.id)
    );
  }

  /**
   * Whether any listed row is selected. Rows kept selected on other pages
   * don't make this page's select-all checkbox partly checked.
   */
  function someListedRowsSelected(): boolean {
    return props.table
      .getFilteredRowModel()
      .flatRows.some((row) => row.getIsSelected());
  }

  function toggleAllSelected(event: Event): void {
    if (selectionDisabled.value) return;
    props.selection?.onToggleAllSelected(
      (event.target as HTMLInputElement).checked
    );
  }

  function selectRow(row: Row<CraftTableFeatures, TData>, event: Event): void {
    if (selectionDisabled.value) return;
    const shiftKey = pendingShiftKey.value;
    pendingShiftKey.value = false;

    props.selection?.selectRow(row, {
      checked: (event.target as HTMLInputElement).checked,
      shiftKey,
    });
  }

  function onRowClick(
    row: Row<CraftTableFeatures, TData>,
    event: MouseEvent
  ): void {
    emit('rowClick', row, event);
    if (
      props.rowBehavior?.onClick?.(row.original, event) ||
      event.defaultPrevented ||
      selectionDisabled.value
    )
      return;
    props.selection?.selectRowFromEvent(row, event);
  }

  function onRowDblClick(
    row: Row<CraftTableFeatures, TData>,
    event: MouseEvent
  ): void {
    if (props.rowBehavior?.onDblClick?.(row.original, event)) {
      event.preventDefault();
    }
  }

  const rootRef = useTemplateRef<HTMLElement>('root-ref');
  const loadingRef = useTemplateRef<CraftSpinner>('loading-ref');

  const {
    setItemRef,
    setHandleRef,
    getDragState,
    getDropEdge,
    startKeyboardMove,
    isKeyboardMove,
  } = useDragAndDrop({
    getItemIds: () => reorderableRows().map((row) => row.id),
    // Indexes among the reorderable rows, which `reorder` counts among all.
    onReorder: (startIndex, finishIndex) => {
      const indexes = reorderableRows().map((row) => row.index);
      emit(
        'reorder',
        indexes[startIndex]!,
        indexes[finishIndex]!,
        isKeyboardMove()
      );
    },
    enabled: () =>
      !readOnly.value && props.reorderable && !props.interactionsDisabled,
  });

  const id = useId();
  const columnSortInstructionId = `column-sort-instructions-${id}`;
  const titleString = computed(() => {
    return props.title ? `${props.title}, ` : null;
  });

  function resolveMetaClasses(value: HTMLAttributes['class']) {
    return value;
  }

  /** Whether a column's header and cells align to the end. */
  function isEndAligned(column: Column<CraftTableFeatures, TData>) {
    return props.alignColumns && column.columnDef.meta?.align === 'end';
  }

  /**
   * The sort icon a column's header shows: both arrows while it isn't
   * sorted, or the direction it's sorted in.
   */
  function sortIconName(column: Column<CraftTableFeatures, TData>) {
    const sorted = column.getIsSorted();
    if (sorted === 'asc' || sorted === 'desc') {
      return sorted;
    }
    return column.getCanSort() ? 'arrow-up-arrow-down' : null;
  }

  // Re-sorting reloads the index's data, and `loading` swaps the whole
  // <table> out for the spinner while that happens (see `v-if="loading"`
  // below), tearing down the sort button the user just pressed along with
  // it. Move focus onto the spinner once it mounts — `craft-spinner` has
  // its own internal tabindex="-1" wrapper and forwards `.focus()` to it —
  // then return focus to the same column's sort button once the table
  // remounts with the new data.
  const pendingSortFocusHeaderId = ref<string | null>(null);

  // `craft-spinner`'s default slot is its accessible name (a visually-hidden
  // span) — without it, a screen reader announces nothing when focus lands
  // there. Distinguish the sort-triggered reload from any other cause
  // (filters, pagination, source switches, …) since only the former moves
  // focus onto the spinner in the first place.
  const loadingLabel = computed(() =>
    pendingSortFocusHeaderId.value ? t('Sorting') : t('Loading')
  );

  function captureFocusedHeaderId(): string | null {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !rootRef.value?.contains(active)) {
      return null;
    }
    return active.closest<HTMLElement>('th[id]')?.id ?? null;
  }

  watch(
    () => props.loading,
    async (isLoading, wasLoading) => {
      if (isLoading) {
        pendingSortFocusHeaderId.value = captureFocusedHeaderId();
        if (!pendingSortFocusHeaderId.value) return;
        await nextTick();
        loadingRef.value?.focus();
        return;
      }

      if (wasLoading && pendingSortFocusHeaderId.value) {
        const headerId = pendingSortFocusHeaderId.value;
        pendingSortFocusHeaderId.value = null;
        await nextTick();
        rootRef.value
          ?.querySelector<HTMLElement>(`#${CSS.escape(headerId)}`)
          ?.querySelector<HTMLButtonElement>('button')
          ?.focus();
      }
    }
  );

  function getAriaSortAttribute(
    column: Column<CraftTableFeatures, TData>
  ): 'ascending' | 'descending' | 'none' | undefined {
    if (column.getCanSort()) {
      if (column.getIsSorted()) {
        return column.getIsSorted() === 'asc' ? 'ascending' : 'descending';
      }
      return 'none';
    }
  }

  const visibleColumnCount = computed(() => {
    const columns = props.table.getAllColumns();
    const visibleColumns = columns.filter(
      (column: Column<CraftTableFeatures, TData>) => column.getIsVisible()
    );
    let columnCount = visibleColumns.length;

    if (props.reorderable) {
      columnCount += 1;
    }

    return columnCount + leadingColumnTracks.value.length;
  });

  const showPlaceholders = computed(() => props.placeholderRows > 0);

  /** Varies the placeholder lines' lengths, the same way on every render. */
  function placeholderWidth(rowIdx: number, cellIdx: number): string {
    return `${50 + ((rowIdx * 7 + cellIdx * 13) % 5) * 10}%`;
  }

  function hideBottomBorder(rowIdx: number) {
    return (
      !props.withBottomBorder &&
      rowIdx === props.table.getRowModel().rows.length - 1
    );
  }

  function isRowReorderable(row: Row<CraftTableFeatures, TData>): boolean {
    return props.canReorderRow?.(row.original) ?? true;
  }

  function reorderableRows(): Row<CraftTableFeatures, TData>[] {
    return props.table
      .getRowModel()
      .rows.filter((row) => isRowReorderable(row));
  }

  /**
   * Lines the drag handles up with the table's edge, when the table is
   * aligned with its container and they're the first cell in each row.
   */
  const slots = useSlots();

  /** A header row with nothing visible in it would only add an empty row. */
  const allHeadersSrOnly = computed(
    () =>
      !selectable.value &&
      !(props.reorderable && !readOnly.value) &&
      !slots['leading-header'] &&
      props.table
        .getVisibleLeafColumns()
        .every((column) => column.columnDef.meta?.headerSrOnly)
  );

  const reorderHandleFlush = computed(() =>
    props.appearance === TableAppearance.Aligned &&
    !selectable.value &&
    !slots['leading-cells']
      ? 'inline-start'
      : undefined
  );

  /** The first and last indexes rows can move between. */
  const reorderBounds = computed(() => {
    const indexes = reorderableRows().map((row) => row.index);

    return {first: Math.min(...indexes), last: Math.max(...indexes)};
  });

  function getRowPosition(index: number) {
    if (reorderBounds.value.first === reorderBounds.value.last) {
      return 'only';
    }

    if (index === reorderBounds.value.first) {
      return 'first';
    }

    if (index === reorderBounds.value.last) {
      return 'last';
    }

    return 'middle';
  }

  function focusRowByIndex(index: number, el: HTMLElement) {
    const table = el.closest('table');
    const rows = table?.querySelectorAll<HTMLElement>('tbody > tr[tabindex]');
    rows?.[index]?.focus();
  }

  function onRowKeydown(
    row: Row<CraftTableFeatures, TData>,
    index: number,
    event: KeyboardEvent
  ) {
    emit('rowKeydown', row, index, event);

    if (event.defaultPrevented || !(event.currentTarget instanceof HTMLElement))
      return;
    if (
      !event.currentTarget.hasAttribute('tabindex') ||
      event.target !== event.currentTarget
    )
      return;

    if (props.rowBehavior?.onKeydown?.(row.original, event)) {
      event.preventDefault();
      return;
    }

    if (props.interactionsDisabled || props.loading) return;

    if (
      selectable.value &&
      !readOnly.value &&
      (event.key === ' ' || event.key === 'Enter')
    ) {
      event.preventDefault();
      props.selection?.toggleRow(row);
      return;
    }

    const rows = props.table.getRowModel().rows;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      const next =
        event.key === 'ArrowDown'
          ? Math.min(index + 1, rows.length - 1)
          : Math.max(index - 1, 0);
      if (selectable.value && !readOnly.value && event.shiftKey && rows[next]) {
        props.selection?.extendSelectionTo(rows[next]);
      }
      focusRowByIndex(next, event.currentTarget);
    }
  }
</script>

<template>
  <div
    ref="root-ref"
    :class="{'flex flex-1 flex-col': loading && !showPlaceholders}"
  >
    <div
      v-if="loading && !showPlaceholders"
      class="grid flex-1 place-items-center min-h-20"
    >
      <craft-spinner ref="loading-ref">{{ loadingLabel }}</craft-spinner>
    </div>
    <table
      v-else
      :class="{
        'cp-table': true,
        'cp-table--compact': spacing === TableSpacing.Compact,
        'cp-table--spacious': spacing === TableSpacing.Spacious,
        'cp-table--auto': layout === 'auto',
        'cp-table--flush': appearance === TableAppearance.Flush,
        'cp-table--aligned': appearance === TableAppearance.Aligned,
      }"
    >
      <caption class="sr-only">
        {{ titleString }}
        <span :id="columnSortInstructionId">{{
          t('Column headers with buttons are sortable')
        }}</span>
      </caption>
      <thead :class="{'sr-only': allHeadersSrOnly}">
        <tr
          v-for="headerGroup in table.getHeaderGroups()"
          :key="headerGroup.id"
        >
          <slot name="leading-header" />
          <th
            v-if="selectable"
            class="cp-table-cell cp-table-cell--header cp-table-cell--select"
            scope="col"
          >
            <craft-checkbox
              v-if="table.options.enableMultiRowSelection !== false"
              label-sr-only
              .checked="table.getIsAllRowsSelected()"
              .indeterminate="
                someListedRowsSelected() && !table.getIsAllRowsSelected()
              "
              .disabled="selectionDisabled"
              @change="toggleAllSelected"
              ><label slot="label">{{ t('Select all') }}</label></craft-checkbox
            >
          </th>
          <template v-if="!readOnly && reorderable">
            <th class="cell cell--header">
              <span class="sr-only">{{ t('Reorder') }}</span>
            </th>
          </template>
          <th
            v-for="header in headerGroup.headers"
            :key="header.id"
            :colSpan="header.colSpan"
            :id="tableHeaderId(table, header.id)"
            :class="[
              {
                'cp-table-cell': true,
                'cp-table-cell--header': true,
                'cursor-pointer select-none': header.column.getCanSort(),
                'cp-table-cell--align-end': isEndAligned(header.column),
              },
              resolveMetaClasses(header.column.columnDef.meta?.columnClass),
              resolveMetaClasses(header.column.columnDef.meta?.headerClass),
            ]"
            scope="col"
            :aria-sort="getAriaSortAttribute(header.column)"
          >
            <div
              class="flex gap-sm items-center [.text-center>&]:justify-center"
              :class="{
                'sr-only': header.column.columnDef.meta?.headerSrOnly,
                'justify-end': isEndAligned(header.column),
              }"
            >
              <ColumnHeaderTitle
                :is-sortable="header.column.getCanSort()"
                :disabled="interactionsDisabled"
                :sort-instructions-id="columnSortInstructionId"
                @sort-column="header.column.getToggleSortingHandler()?.($event)"
              >
                <!-- In an end-aligned column the icon leads, so the label ends
                     on the same edge as the values below it. -->
                <template
                  v-if="
                    isEndAligned(header.column) && sortIconName(header.column)
                  "
                  ><craft-icon :name="sortIconName(header.column)"></craft-icon
                  >&nbsp;</template
                ><FlexRender
                  v-if="!header.isPlaceholder"
                  :header="header"
                /><template
                  v-if="
                    !isEndAligned(header.column) && sortIconName(header.column)
                  "
                  >&nbsp;<craft-icon
                    :name="sortIconName(header.column)"
                  ></craft-icon
                ></template>
              </ColumnHeaderTitle>

              <template v-if="header.column.columnDef.meta?.headerTip">
                <craft-info-icon>{{
                  header.column.columnDef.meta.headerTip
                }}</craft-info-icon>
              </template>
            </div>
          </th>
        </tr>
        <tr v-if="$slots['header-after']" class="cp-table-header-after">
          <td :colspan="visibleColumnCount" class="cp-table-cell">
            <slot name="header-after" />
          </td>
        </tr>
      </thead>
      <tbody>
        <template v-if="showPlaceholders">
          <tr
            v-for="rowIdx in placeholderRows"
            :key="`placeholder-${rowIdx}`"
            class="cp-table-row"
            aria-hidden="true"
          >
            <td v-if="selectable" class="cp-table-cell cp-table-cell--select">
              <PlaceholderShape class="cp-table-placeholder-checkbox" />
            </td>
            <td v-if="reorderable && !readOnly"></td>
            <td
              v-for="(column, cellIdx) in table.getVisibleLeafColumns()"
              :key="column.id"
              :class="[
                'cp-table-cell',
                `cp-table-cell--${column.id}`,
                {'cp-table-cell--align-end': isEndAligned(column)},
                resolveMetaClasses(column.columnDef.meta?.columnClass),
                resolveMetaClasses(column.columnDef.meta?.cellClass),
              ]"
            >
              <slot
                name="placeholder-cell"
                :column="column"
                :index="cellIdx"
                :width="placeholderWidth(rowIdx, cellIdx)"
              >
                <PlaceholderShape
                  :style="{maxInlineSize: placeholderWidth(rowIdx, cellIdx)}"
                />
              </slot>
            </td>
          </tr>
        </template>
        <template v-else-if="table.getRowModel().rows.length > 0">
          <tr
            v-for="(row, rowIdx) in table.getRowModel().rows"
            :key="row.id"
            :ref="
              (el) => {
                setItemRef(el as HTMLTableRowElement, row.id);
                emit('rowRef', el as Element | null, row);
              }
            "
            :class="{
              row: true,
              'cp-table-row': true,
              sel: !!selection && row.getIsSelected(),
              'cp-table-row--clickable':
                selectable && !selectionDisabled && row.getCanSelect(),
              'cp-drag-source':
                !readOnly && getDragState(row.id).type !== 'idle',
            }"
            :tabindex="selectable ? 0 : undefined"
            v-bind="rowAttributes?.(row)"
            @click="onRowClick(row, $event)"
            @dblclick="onRowDblClick(row, $event)"
            @keydown="onRowKeydown(row, rowIdx, $event)"
          >
            <slot
              name="leading-cells"
              :row="row"
              :hide-bottom-border="hideBottomBorder(rowIdx)"
            />
            <td
              v-if="selectable"
              class="cp-table-cell cp-table-cell--select"
              :class="{'border-b-0': hideBottomBorder(rowIdx)}"
            >
              <craft-checkbox
                label-sr-only
                .checked="row.getIsSelected()"
                .disabled="selectionDisabled || !row.getCanSelect()"
                @click="pendingShiftKey = $event.shiftKey"
                @change="selectRow(row, $event)"
                ><label slot="label">{{
                  t('Select {label}', {label: rowLabel(row)})
                }}</label></craft-checkbox
              >
            </td>
            <template v-if="reorderable && !readOnly">
              <td
                class="cp-table-cell--reorder"
                :class="{'border-b-0': hideBottomBorder(rowIdx)}"
              >
                <div v-if="isRowReorderable(row)">
                  <craft-reorder-button
                    .disabled="interactionsDisabled"
                    .moveMode="true"
                    @craft-reorder-start="
                      (e: Event) =>
                        startKeyboardMove({
                          index: reorderableRows().indexOf(row),
                          button: e.target as CraftReorderButton,
                          label: rowLabel(row),
                        })
                    "
                    @craft-reorder="
                      (e: CustomEvent<{direction: 'up' | 'down'}>) =>
                        emit(
                          'reorder',
                          row.index,
                          e.detail.direction === 'up'
                            ? row.index - 1
                            : row.index + 1,
                          false
                        )
                    "
                    :position="getRowPosition(row.index)"
                    :flush="reorderHandleFlush"
                    :ref="(el: any) => setHandleRef(el, row.id)"
                  ></craft-reorder-button>
                </div>

                <!-- Drop indicator spans entire row, positioned from this cell -->
                <DropIndicator :edge="getDropEdge(row.id)" />
              </td>
            </template>
            <component
              v-for="(cell, cellIdx) in row.getVisibleCells()"
              :is="cell.column.columnDef.meta?.cellTag ?? 'td'"
              :key="cell.id"
              :scope="
                cell.column.columnDef.meta?.cellTag === 'th' ? 'row' : undefined
              "
              :class="[
                {
                  'cp-table-cell': true,
                  [`cp-table-cell--${cell.column.id}`]: true,
                  'cp-table-cell--wrap': cell.column.columnDef.meta?.wrap,
                  'cp-table-cell--align-end': isEndAligned(cell.column),
                  'border-b-0': hideBottomBorder(rowIdx),
                },
                resolveMetaClasses(cell.column.columnDef.meta?.columnClass),
                resolveMetaClasses(cell.column.columnDef.meta?.cellClass),
              ]"
            >
              <slot name="cell" :cell="cell" :row="row" :index="cellIdx">
                <FlexRender :cell="cell" />
              </slot>
            </component>
          </tr>
        </template>
        <template v-else-if="emptyRow">
          <tr style="--_cell-spacing-inline: 0; --_cell-spacing-block: 0">
            <td :colspan="visibleColumnCount">
              <slot name="empty-row">
                <craft-empty
                  :label="t('No results')"
                  icon="empty-set"
                ></craft-empty>
              </slot>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>

<style scoped lang="scss">
  :deep(.cp-table-cell--header) {
    white-space: nowrap;
  }
  :deep(.cp-table-cell--header[aria-sort]) {
    &:hover,
    &:focus-within {
      background-color: var(--c-color-fill-loud);
      color: var(--c-color-on-loud);
    }
  }
  :deep(.cp-table-cell--wrap) {
    white-space: normal;
  }
  // Quantities line up on their last digit. The wider end padding keeps a
  // value from running into a start-aligned column after it; the last
  // column keeps the table's own edge padding.
  :deep(.cp-table-cell.cp-table-cell--align-end) {
    text-align: end;

    &:not(:last-child) {
      padding-inline-end: calc(var(--c-spacing) * 5);
    }
  }
  :deep(.cp-table-cell) {
    width: min-content;
  }
  // Selection and thin columns hug their content rather than claiming a
  // data-column share. Doubled class so it outranks wrappers that restate the
  // `min-content` width.
  :deep(.cp-table-cell.cp-table-cell--select),
  :deep(.cp-table-cell.thin) {
    width: 1px;
    white-space: nowrap;
  }
  .cp-table-header-after > .cp-table-cell {
    width: auto;
    height: auto;
    padding-block: var(--c-spacing-sm);
    white-space: normal;
    background-color: var(--c-surface-sunken);
  }
  .cp-table-cell--reorder {
    overflow: visible;
  }

  .cp-table-placeholder-checkbox {
    inline-size: 1rem;
    block-size: 1rem;
  }

  // A click anywhere on the row selects it, so its text shouldn't offer a text
  // cursor. Links and inputs keep their own.
  :deep(.cp-table-row--clickable) {
    cursor: default;
  }

  // Selected rows take the accent fill a selected chip or thumbnail does, so a
  // selection reads the same whichever view mode you're in. Painted on the
  // cells rather than the row: a `<tr>` background loses to any the cells set.
  // That includes row headers (`meta.cellTag: 'th'`), which have a background
  // of their own.
  :deep(.cp-table-row.sel > :is(td, th)) {
    background-color: var(--c-color-accent-fill-quiet);
  }

  // A hovered row gets a lighter fill than a selected one, so it's easy to
  // follow a row across a wide table. Only with a real hover, so a tap on a
  // touch screen doesn't leave a row highlighted.
  @media (hover: hover) {
    :deep(.cp-table-row--clickable:not(.sel):hover > :is(td, th)) {
      background-color: var(--c-table-row-hover);
    }
  }

  // Cells carry a bottom border only. The one between two selected rows sits
  // inside the selection, so it takes the accent too; the rest stay as they are.
  /* stylelint-disable-next-line craft/has-subject-only -- anchored on one row */
  :deep(.cp-table-row.sel:has(+ .cp-table-row.sel) > td) {
    border-block-end-color: var(--c-color-accent-border-quiet);
  }
</style>
