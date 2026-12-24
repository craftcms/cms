<script setup lang="ts" generic="TData extends Record<string, any>">
  import {
    FlexRender,
    type CellContext,
    type Row,
    type Table,
  } from '@tanstack/vue-table';
  import type {CraftTableFeatures} from '@/common/table/craftTable';
  import {t} from '@craftcms/ui';
  import {computed, type HTMLAttributes, type VNodeChild} from 'vue';
  import DataTable from '@/common/components/DataTable.vue';
  import type {TableRowSelection} from '@/common/composables/useTableRowSelection';
  import type {NestedReorderDirection, ReorderMove} from '@craftcms/ui';
  import type {StructureMove} from '@/modules/elements/index/composables/useElementIndexStructure';
  import {
    type StructureDropType,
    STRUCTURE_INDENT,
    useStructureDrag,
  } from '@/modules/elements/index/composables/useStructureDrag';
  import {
    TableAppearance,
    TableSpacing,
    type TableAppearanceValue,
    type TableSpacingValue,
  } from '@/common/types';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
  import type {ElementIndexItemBehavior} from '@/modules/elements/types/item-behavior';

  const props = withDefaults(
    defineProps<{
      table: Table<CraftTableFeatures, TData>;
      selection: TableRowSelection<TData>;
      title?: string;
      reorderable?: boolean;
      selectable?: boolean;
      loading?: boolean;
      layout?: 'auto' | 'fixed';
      spacing?: TableSpacingValue;
      /**
       * Indents rows by their `level` and adds a leading column of
       * expand/collapse toggles for rows with descendants.
       */
      structure?: boolean;
      isRowCollapsed?: (id: string | number) => boolean;
      /** Whether a row's expand/collapse request is still in flight. */
      isRowPending?: (id: string | number) => boolean;
      /**
       * Whether a structure row can make a given move. With `reorderable`,
       * structure rows reorder as a tree and emit `moveStructureRow`.
       */
      canMoveRow?: (id: string | number, move: StructureMove) => boolean;
      /**
       * Places a structure row can be moved to from its reorder menu, besides
       * up, down, in and out. Choosing one emits `moveStructureRowTo`.
       */
      structureMoves?: (id: string | number) => ReorderMove[];
      itemBehavior?: ElementIndexItemBehavior<any>;
      withBottomBorder?: boolean;
      /** How the table meets its container; see `DataTable`'s `appearance`. */
      appearance?: Exclude<TableAppearanceValue, 'raised'>;
      /**
       * Disables selection, sorting and reordering while a request runs,
       * keeping the controls in place so the layout doesn't shift.
       */
      interactionsDisabled?: boolean;
      /** See `DataTable`'s `placeholderRows`. */
      placeholderRows?: number;
      inlineEditing?: boolean;
      renderCell?: (
        context: CellContext<CraftTableFeatures, TData, unknown>,
        showErrors: boolean
      ) => unknown;
    }>(),

    {
      reorderable: false,
      selectable: false,
      loading: false,
      layout: 'auto',
      structure: false,
      isRowCollapsed: () => false,
      isRowPending: () => false,
      canMoveRow: () => false,
      structureMoves: () => [],
      withBottomBorder: true,
      appearance: TableAppearance.Flush,
      inlineEditing: false,
    }
  );

  const emit = defineEmits<{
    toggleStructure: [id: string | number];
    moveStructureRow: [
      id: string | number,
      move: StructureMove,
      announced?: boolean,
    ];
    moveStructureRowTo: [id: string | number, value: string];
    /**
     * `withDraggees` is false for a keyboard Move, which moves only the row,
     * not the rest of the selection.
     */
    reorder: [startIndex: number, finishIndex: number, withDraggees: boolean];
  }>();

  const readOnly = computed(() => props.selection.readOnly.value);
  function renderInlineCell(
    context: CellContext<CraftTableFeatures, TData, unknown>
  ): VNodeChild {
    const showErrors = context.row.getVisibleCells()[0]?.id === context.cell.id;

    return props.renderCell?.(context, showErrors) as VNodeChild;
  }

  const structureDropMoves: Partial<
    Record<StructureDropType, StructureMove['type']>
  > = {
    'reorder-above': 'before',
    'reorder-below': 'after',
    'make-child': 'child',
  };

  const structureDrag = useStructureDrag({
    getRows: () =>
      props.table.getRowModel().rows.map((row: any) => row.original),
    enabled: () =>
      !readOnly.value &&
      props.reorderable &&
      props.structure &&
      !props.interactionsDisabled,
    onMove: (id, move, announced) =>
      emit('moveStructureRow', id, move, announced),
    blockedDrops: (sourceId, targetId) => {
      const blocked = (
        Object.entries(structureDropMoves) as Array<
          [StructureDropType, 'before' | 'after' | 'child']
        >
      )
        .filter(([, type]) => !props.canMoveRow(sourceId, {type, targetId}))
        .map(([dropType]) => dropType);
      const targetLevel =
        props.table
          .getRowModel()
          .rows.find((row: any) => String(row.original.id) === targetId)
          ?.original.level ?? 1;
      // A reparent drop can land at any level above the target's.
      const canReparent = Array.from(
        {length: targetLevel - 1},
        (_, i) => i + 1
      ).some((level) =>
        props.canMoveRow(sourceId, {type: 'reparent', targetId, level})
      );

      return canReparent ? blocked : [...blocked, 'reparent'];
    },
  });

  function structureDropEdge(rowId: string | number) {
    const instruction = structureDrag.instructionFor(rowId);
    switch (instruction?.type) {
      case 'reorder-above':
        return 'top';
      case 'reorder-below':
      case 'reparent':
        return 'bottom';
      default:
        return null;
    }
  }

  /** Indents a structure row's drop line to the level the row would take. */
  function structureDropInset(rowId: string | number): string | undefined {
    const instruction = structureDrag.instructionFor(rowId);
    const level =
      instruction?.type === 'reparent'
        ? instruction.desiredLevel
        : instruction?.type === 'reorder-above' ||
            instruction?.type === 'reorder-below'
          ? instruction.currentLevel
          : 0;

    return level ? `${level * STRUCTURE_INDENT}px` : undefined;
  }

  function structurePosition(id: string | number) {
    const up = props.canMoveRow(id, {type: 'up'});
    const down = props.canMoveRow(id, {type: 'down'});
    if (!up && !down) return 'only';
    if (!up) return 'first';
    if (!down) return 'last';
    return 'middle';
  }

  function onStructureReorder(
    id: string | number,
    event: CustomEvent<{direction: NestedReorderDirection}>
  ) {
    emit('moveStructureRow', id, {type: event.detail.direction});
  }

  const leadingColumnTracks = computed(() => [
    ...(props.structure ? ['44px'] : []),
    ...(props.structure && props.reorderable && !readOnly.value
      ? ['44px']
      : []),
  ]);

  function rowAttributes(row: Row<CraftTableFeatures, TData>): HTMLAttributes {
    return {
      ...props.itemBehavior?.attrs?.(row.original),
      style: props.structure
        ? {'--structure-level': row.original.level ?? 1}
        : undefined,
      class: {
        error: props.itemBehavior?.hasErrors?.(row.original),
        'cp-drag-source': structureDrag.isDragging(row.id),
        'row--drop-child':
          structureDrag.instructionFor(row.id)?.type === 'make-child',
      },
    };
  }

  function rowLabel(row: Row<CraftTableFeatures, TData>): string {
    return row.original.label ?? String(row.original.id);
  }
</script>

<template>
  <DataTable
    :table="table"
    :selection="selectable ? selection : undefined"
    :title="title"
    :loading="loading"
    :read-only="readOnly"
    :layout="layout"
    :spacing="spacing"
    :with-bottom-border="withBottomBorder"
    :appearance="appearance"
    :reorderable="reorderable && !structure"
    :interactions-disabled="interactionsDisabled"
    :placeholder-rows="placeholderRows"
    :align-columns="!inlineEditing"
    :leading-column-tracks="leadingColumnTracks"
    :row-attributes="rowAttributes"
    :row-behavior="itemBehavior"
    @row-ref="(el, row) => structureDrag.setRowRef(el, row.id)"
    @reorder="(from, to, announced) => emit('reorder', from, to, !announced)"
  >
    <template #leading-header>
      <th
        v-if="structure"
        class="cp-table-cell cp-table-cell--header cp-table-cell--structure"
        scope="col"
      >
        <span class="sr-only">{{ t('Expand or collapse') }}</span>
      </th>
      <th
        v-if="structure && !readOnly && reorderable"
        scope="col"
        class="cell cell--header"
      >
        <span class="sr-only">{{ t('Reorder') }}</span>
      </th>
    </template>
    <template #leading-cells="{row, hideBottomBorder}">
      <td
        v-if="structure"
        class="cp-table-cell cp-table-cell--structure"
        :class="{'border-b-0': hideBottomBorder}"
      >
        <craft-button
          v-if="row.original.hasDescendants"
          class="cp-table-structure-toggle"
          type="button"
          variant="plain"
          size="small"
          :flush="
            appearance === TableAppearance.Aligned ? 'inline-start' : undefined
          "
          icon
          .loading="isRowPending(row.original.id)"
          :aria-expanded="String(!isRowCollapsed(row.original.id))"
          @click.stop="emit('toggleStructure', row.original.id)"
        >
          <craft-icon
            :name="
              isRowCollapsed(row.original.id) ? 'chevron-right' : 'chevron-down'
            "
            :label="
              isRowCollapsed(row.original.id)
                ? t('Expand {title}', {title: rowLabel(row)})
                : t('Collapse {title}', {title: rowLabel(row)})
            "
          ></craft-icon>
        </craft-button>

        <!-- Drop indicator spans entire row, positioned from this cell -->
        <DropIndicator
          v-if="reorderable && !readOnly"
          :edge="structureDropEdge(row.id)"
          :inset="structureDropInset(row.id)"
        />
      </td>
      <td
        v-if="reorderable && !readOnly && structure"
        class="cp-table-cell cp-table-cell--structure-reorder"
        :class="{'border-b-0': hideBottomBorder}"
      >
        <div>
          <craft-reorder-button
            nested
            .disabled="interactionsDisabled"
            :position="structurePosition(row.original.id)"
            .canIndent="canMoveRow(row.original.id, {type: 'indent'})"
            .canOutdent="canMoveRow(row.original.id, {type: 'outdent'})"
            .moves="structureMoves(row.original.id)"
            move-mode
            @craft-reorder-start="
              (event: Event) =>
                structureDrag.startKeyboardMove({
                  index: table.getRowModel().rows.indexOf(row),
                  button: event.target as CraftReorderButton,
                  label: rowLabel(row),
                })
            "
            :ref="(el: any) => structureDrag.setHandleRef(el, row.id)"
            @craft-reorder="onStructureReorder(row.original.id, $event)"
            @craft-move="
              (e: CustomEvent<{value: string}>) =>
                emit('moveStructureRowTo', row.original.id, e.detail.value)
            "
          ></craft-reorder-button>
        </div>
      </td>
    </template>
    <template #cell="{cell, row, index}">
      <craft-icon
        v-if="index === 0 && itemBehavior?.hasErrors?.(row.original)"
        name="triangle-exclamation"
        :label="t('Error')"
      />
      <FlexRender
        v-if="inlineEditing && renderCell"
        :render="renderInlineCell"
        :props="cell.getContext()"
      />
      <div v-else-if="structure && index === 0" class="cp-table-structure">
        <span class="sr-only"
          >{{ t('Level {level}', {level: row.original.level ?? 1}) }}
        </span>
        <FlexRender :cell="cell" />
      </div>
      <FlexRender v-else :cell="cell" />
    </template>
    <template #header-after v-if="$slots['header-after']"
      ><slot name="header-after"
    /></template>
    <template #empty-row v-if="$slots['empty-row']"
      ><slot name="empty-row"
    /></template>
    <template #placeholder-cell="placeholder" v-if="$slots['placeholder-cell']">
      <slot name="placeholder-cell" v-bind="placeholder" />
    </template>
  </DataTable>
</template>

<style scoped lang="scss">
  :deep(.cell) {
    white-space: nowrap;
  }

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

  :deep(.cell--wrap) {
    white-space: normal;
  }

  :deep(.cp-table-cell .inline-chips) {
    flex-wrap: nowrap;
  }

  :deep(.cp-table-cell) {
    width: min-content;
  }

  :deep(.cp-table-cell--title) {
    width: 45%;
    min-width: 14rem;
  }

  // With no other data columns to take the rest of the row, the leading
  // columns would split it.
  :deep(.cp-table-cell--title:last-child) {
    width: auto;
  }

  :deep(.cp-table-row) {
    --_structure-indent: calc(
      var(--structure-indent-step, 44px) * (var(--structure-level, 1) - 1)
    );
  }

  // Holds the toggle's footprint whether or not this row has one: the table
  // isn't in grid mode, so column widths come from content, and a collapsed
  // empty column would jump the moment a row first gained children.
  :deep(.cp-table-cell--structure) {
    inline-size: var(--c-size-control-sm);
    min-inline-size: var(--c-size-control-sm);
  }

  :deep(.cp-table-cell--structure-reorder),
  :deep(.cp-table-cell--structure) {
    padding-inline: 0;
  }

  // In a flush table, the first of these starts at the container's edge,
  // left of the content, which is 16px in. When the container's padding
  // grows past that, they move in by the difference, so they keep their
  // place beside the content.
  :deep(
    .cp-table--flush
      tr
      > :is(
        .cp-table-cell--structure,
        .cp-table-cell--structure-reorder
      ):first-child
  ) {
    padding-inline-start: max(
      0px,
      var(--cp-container-padding) - var(--c-spacing-lg)
    );
  }

  :deep(.cp-table-cell--structure),
  :deep(.cp-table-cell--structure-reorder),
  :deep(.cp-table-cell--structure ~ .cp-table-cell--select) {
    overflow: visible;
  }

  :deep(.cp-table-structure-toggle),
  :deep(.cp-table-cell--structure-reorder > div),
  :deep(.cp-table-cell--structure ~ .cp-table-cell--select > craft-checkbox) {
    position: relative;
    z-index: 1;
    inset-inline-start: var(--_structure-indent);
  }

  :deep(.cp-table-structure-toggle:dir(rtl) craft-icon[name='chevron-right']) {
    transform: scaleX(-1);
  }

  :deep(.cp-table-structure) {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
    padding-inline-start: var(--_structure-indent);
  }

  :deep(.cell--drag-handle) {
    width: 40px;
    padding-inline: var(--c-spacing-sm);
    position: relative;
    overflow: visible;
  }

  :deep(.row--drop-child > td) {
    background-color: var(--c-drop-target-fill);
  }

  @media (forced-colors: active) {
    :deep(.row--drop-child) {
      outline: 2px solid Highlight;
      outline-offset: -2px;
    }
  }
</style>
