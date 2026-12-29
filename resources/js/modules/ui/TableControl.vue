<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/icon/icon';
  import '@craftcms/ui/components/info-icon/info-icon';
  import '@craftcms/ui/components/reorder-button/reorder-button';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useElementSize} from '@vueuse/core';
  import {computed, nextTick, onMounted, ref} from 'vue';
  import {inputName, pathsMatch} from './runtime';
  import {useOptionalUiRenderer} from './renderer/context';
  import type {
    NestedUiPayload,
    UiChange,
    UiChangeKind,
    UiControlPayload,
    UiNodePayload,
    UiPayload,
    UiValue,
  } from './types';
  import TableCell from './table/TableCell.vue';
  import {rowFields} from './table/rowUis';
  import {firstFocusableWithin, isInteractiveClick} from '@/common/utils/dom';
  import {useReorderableRows} from '@/common/composables/useReorderableRows';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import {useAutopopulation} from './table/useAutopopulation';
  import {useTableRows} from './table/useTableRows';
  import {useTableBehavior} from './table/useTableBehavior';
  import {parseTsv} from './table/tsv';
  import type {TableControlProps, TableRow, TableValue} from './table/types';

  const props = defineProps<{
    control: UiControlPayload<TableControlProps>;
    value: TableValue;
    editable: boolean;
    values?: UiPayload['values'];
    errors?: UiPayload['errors'];
    touchedPaths?: Set<string>;
    uiScope?: string[];
    uiRefreshable?: boolean;
  }>();
  const emit = defineEmits<{
    (
      event: 'update:value',
      value: TableValue,
      kind: UiChangeKind,
      change?: UiChange
    ): void;
  }>();
  const slots = defineSlots<{
    'row-actions'(props: {
      row: TableRow;
      index: number;
      rowKey: string;
    }): unknown;
  }>();
  const host = ref<HTMLElement>();
  const status = ref('');
  const structure = useOptionalUiRenderer()?.synchronizeStructure;
  const {rows, uis, keyed, externalValue, createRow, rowUi} =
    useTableRows(props);
  const {pending, errorsCleared, clearErrors} = useTableBehavior(
    () => props.control.path,
    () => keyed.value
  );
  const autopopulation = useAutopopulation();
  const columns = computed(() => Object.entries(props.control.props.columns));

  /** Widths without a unit are pixels, as in Craft 5. */
  function columnWidth(width: string | number | undefined) {
    const trimmed = String(width ?? '').trim();
    return /^\d*\.?\d+$/.test(trimmed) ? `${trimmed}px` : trimmed || undefined;
  }

  const rowIdField = computed(() =>
    typeof props.control.props.includeRowId === 'string'
      ? props.control.props.includeRowId
      : 'rowId'
  );
  const autopopulations = computed(() =>
    columns.value.flatMap(([key, column]) => {
      if (!column.autopopulate) return [];
      return [
        key === 'heading' && column.autopopulate === 'handle'
          ? {source: key, target: column.autopopulate}
          : {source: column.autopopulate, target: key},
      ];
    })
  );
  const visibleColumns = computed(() =>
    columns.value.filter(([, column]) => column.type !== 'hidden')
  );

  function heading(key: string): string {
    const column = props.control.props.columns[key]!;
    return String(column.heading ?? column.label ?? key);
  }

  function cellLabel(heading: string, name: string, index: number): string {
    return name
      ? t('{heading}, {name}', {heading, name})
      : t('{heading}, row {row}', {heading, row: index + 1});
  }

  const canAdd = computed(
    () =>
      props.editable &&
      !pending.value &&
      !props.control.props.staticRows &&
      props.control.props.allowAdd &&
      (props.control.props.maxRows == null ||
        rows.value.length < props.control.props.maxRows)
  );
  const canDelete = computed(
    () =>
      props.editable &&
      !pending.value &&
      !props.control.props.staticRows &&
      props.control.props.allowDelete &&
      rows.value.length > (props.control.props.minRows ?? 0)
  );
  const canReorder = computed(
    () =>
      props.editable &&
      !pending.value &&
      !props.control.props.staticRows &&
      props.control.props.allowReorder
  );
  const {setRowRef, setHandleRef, getDragState, getDropState} =
    useReorderableRows({
      getRowIds: () => rows.value.map((row) => row.id),
      onReorder: moveRow,
      enabled: () => Boolean(canReorder.value),
    });

  function closestEdge(id: string) {
    const state = getDropState(id);
    return state.type === 'is-over' ? state.closestEdge : null;
  }
  const effectiveValues = computed(() => props.values ?? {});
  const effectiveTouched = computed(
    () => props.touchedPaths ?? new Set<string>()
  );
  const hiddenRows = computed(() => new Set(props.control.props.hiddenRows));
  const headingColumn = computed(
    () =>
      columns.value.find(
        ([, column]) => column.type === 'heading' && !column.html
      )?.[0]
  );
  /** Each row's cells by column. Reads no cell values, so editing a cell keeps every row's map. */
  const rowCells = computed(() =>
    rows.value.map((_, index) => {
      const cells = new Map<string, UiNodePayload>();

      for (const field of rowFields(rowUi(index)?.nodes ?? [])) {
        const column = field.control?.path.at(-1);

        if (column !== undefined && !cells.has(column)) {
          cells.set(column, field);
        }
      }

      return cells;
    })
  );

  function rowName(row: TableRow): string {
    return headingColumn.value === undefined
      ? ''
      : String(row.value[headingColumn.value] ?? '').trim();
  }

  /**
   * What a row's markup depends on besides its cells' own components, for
   * `v-memo`, so editing a cell re-renders only its row. Edits give a row a new
   * `value` object. The `row-actions` slot reads its owner's state, which this
   * can't see, so rows always re-render when one is given.
   */
  function rowMemo(row: TableRow, index: number): unknown[] {
    return [
      row.value,
      row.key,
      index,
      rowCells.value[index],
      rows.value.length,
      props.control,
      props.editable,
      props.errors,
      props.values,
      props.touchedPaths,
      props.uiScope,
      props.uiRefreshable,
      errorsCleared.value,
      pending.value,
      hiddenRows.value,
      getDragState(row.id),
      getDropState(row.id),
      slots['row-actions'] && {},
      staticCells.value,
      activatedCells.value[row.id],
      stacked.value,
    ];
  }

  /**
   * Tables with more cells than this draw their text and number cells as plain
   * textareas and number inputs until each is focused, as building every cell's control makes big tables
   * slow to load and edit.
   */
  const STATIC_CELL_THRESHOLD = 250;
  /** Previews size to their text the way the controls do only where browsers support `field-sizing`. */
  const previewsFit =
    typeof CSS !== 'undefined' && CSS.supports?.('field-sizing', 'content');
  const staticCells = computed(
    () =>
      previewsFit &&
      props.editable &&
      rows.value.length * visibleColumns.value.length > STATIC_CELL_THRESHOLD
  );
  /** The columns of each row, by row ID, whose controls have been built. */
  const activatedCells = ref<Record<string, ReadonlySet<string>>>({});
  const scroller = ref<HTMLElement>();
  const {width: scrollerWidth} = useElementSize(scroller);
  /** Whether the table stacks its cells, as its `cp-editable-table` container query does below 25rem. */
  const stacked = computed(
    () =>
      scrollerWidth.value > 0 &&
      scrollerWidth.value <
        25 * parseFloat(getComputedStyle(document.documentElement).fontSize)
  );

  function cellNode(index: number, key: string): UiNodePayload {
    return rowCells.value[index]!.get(key)!;
  }

  function numberCell(index: number, key: string): boolean {
    return cellNode(index, key).control!.component === 'craft:number';
  }

  /** A preview's name, which says “Value” for a column without a heading where the stacked layout shows it, as `TableCell` does. */
  function previewLabel(row: TableRow, index: number, key: string): string {
    return cellLabel(
      heading(key) || (stacked.value ? t('Value') : ''),
      rowName(row),
      index
    );
  }

  /** Whether a cell shows a plain textarea or number input in place of its control. */
  function previewsCell(row: TableRow, index: number, key: string): boolean {
    if (!staticCells.value || activatedCells.value[row.id]?.has(key)) {
      return false;
    }

    const control = rowCells.value[index]?.get(key)?.control;
    const value = row.value[key];

    return (
      control !== undefined &&
      control.mode === 'editable' &&
      // One-row textareas and plain number inputs, which previews can match exactly
      ((control.component === 'craft:textarea' &&
        Number(control.props.rows ?? 2) <= 1) ||
        (control.component === 'craft:number' &&
          !control.props.locale &&
          !control.props.prefix &&
          !control.props.suffix &&
          control.props.size == null &&
          !control.props.dir)) &&
      !control.props.showCharsLeft &&
      !control.props.enlarged &&
      control.props.maxLength == null &&
      !control.props.monospace &&
      !control.props.textExpanderTriggers &&
      !props.control.props.columns[key]?.static &&
      !disabledCell(row, key) &&
      (value == null || ['string', 'number'].includes(typeof value)) &&
      (errorsCleared.value ||
        !props.control.props.errors?.[rowKey(index)]?.[key]) &&
      !(props.errors ?? []).some((error) =>
        pathsMatch(error.path, control.path)
      )
    );
  }

  /** Passes text typed into a preview before its control is built to the table, without line breaks in single-line cells, as the control does. */
  function previewInput(index: number, key: string, event: Event): void {
    const preview = event.target as HTMLInputElement | HTMLTextAreaElement;
    if (
      cellNode(index, key).control!.props.singleLine &&
      /[\r\n]/.test(preview.value)
    ) {
      preview.value = preview.value.replace(/\r\n?|\n/g, ' ');
    }
    updateCell(index, key, preview.value, 'typing');
  }

  /** Keeps a cell's built control from now on, so a focused control isn't swapped back for a preview, such as when its error clears. */
  function keepCell(row: TableRow, key: string): void {
    if (!staticCells.value || activatedCells.value[row.id]?.has(key)) return;
    activatedCells.value = {
      ...activatedCells.value,
      [row.id]: new Set([...(activatedCells.value[row.id] ?? []), key]),
    };
  }

  /** Builds a previewed cell's control and moves focus into it. */
  async function activateCell(row: TableRow, key: string): Promise<void> {
    keepCell(row, key);
    await nextTick();
    await focusRow(row.id, key);
  }

  onMounted(() => {
    synchronizeStructure();
    if (!props.editable) return;

    let added = false;
    while (rows.value.length < (props.control.props.minRows ?? 0)) {
      appendRow();
      added = true;
    }
    if (added) commit('discrete');
  });

  function appendRow(atStart = false): TableRow {
    const value = {...props.control.props.defaultValues};
    for (const [key, column] of columns.value) {
      if (!(key in value))
        value[key] =
          column.value ??
          (['checkbox', 'lightswitch'].includes(column.type) ? false : '');
    }
    const row = createRow(value);
    row.ui = props.control.props.rowTemplate;
    const {includeRowId} = props.control.props;
    if (includeRowId) {
      row.value[rowIdField.value] = row.id;
    }
    if (atStart) {
      rows.value.unshift(row);
    } else {
      rows.value.push(row);
    }
    return row;
  }

  function rowKey(index: number): string {
    return keyed.value ? rows.value[index]!.key : String(index);
  }

  let synchronizedUis: NestedUiPayload[] | undefined;

  /**
   * Tells the renderer about added, removed and reordered rows. `uis` only
   * recomputes when rows or their UIs change, so a cell edit skips comparing
   * every row's UI.
   */
  function synchronizeStructure(): void {
    if (uis.value === synchronizedUis) return;
    structure?.(props.control, uis.value);
    synchronizedUis = uis.value;
  }

  function commit(kind: UiChangeKind, path = props.control.path): void {
    const value = externalValue();
    synchronizeStructure();
    emit('update:value', value, kind, {
      kind,
      path,
      scope: props.uiScope,
      refreshable: Boolean(props.uiRefreshable),
    });
  }

  function disabledCell(row: TableRow, key: string): boolean {
    return columns.value.some(
      ([source, column]) =>
        column.toggle?.some((target) =>
          target === key
            ? !row.value[source]
            : target === `!${key}` && Boolean(row.value[source])
        ) ?? false
    );
  }

  function updateCell(
    index: number,
    key: string,
    value: UiValue,
    kind: UiChangeKind = 'discrete'
  ): void {
    const row = rows.value[index];
    if (
      !props.editable ||
      !row ||
      row.value[key] === value ||
      disabledCell(row, key)
    )
      return;

    setCell(row, key, value);
    commit(kind, [...props.control.path, rowKey(index), key]);
  }

  /** Gives each changed row a new `value` object, which tells its `v-memo` to re-render it. */
  function setCell(row: TableRow, key: string, value: UiValue): void {
    const rowValue = {...row.value};
    autopopulation.update(row.id, rowValue, key, value, autopopulations.value);
    row.value = rowValue;
    if (props.control.props.columns[key]?.radioMode && value) {
      for (const other of rows.value) {
        if (other.id !== row.id && other.value[key] !== false) {
          other.value = {...other.value, [key]: false};
        }
      }
    }
  }

  async function addRow(): Promise<void> {
    if (!canAdd.value) return;

    clearErrors();
    const row = appendRow();
    commit('discrete');
    status.value = t('Row added.');
    await nextTick();
    await focusRow(row.id);
  }

  async function deleteRow(index: number): Promise<void> {
    if (!canDelete.value) return;

    clearErrors();
    autopopulation.forget(rows.value[index]!.id);
    rows.value.splice(index, 1);
    commit('discrete');
    status.value = t('Row deleted.');
    await nextTick();
    const row = rows.value[Math.min(index, rows.value.length - 1)];
    if (row) await focusRow(row.id);
    else host.value?.querySelector<HTMLElement>('[data-add-row]')?.focus();
  }

  async function reorder(
    index: number,
    event: CustomEvent<{direction: 'up' | 'down'}>
  ): Promise<void> {
    const next = event.detail.direction === 'up' ? index - 1 : index + 1;
    if (!moveRow(index, next)) return;

    const invoker = event.currentTarget as HTMLElement;
    await nextTick();
    firstFocusableWithin(invoker)?.focus();
  }

  function moveRow(index: number, next: number): boolean {
    if (!canReorder.value || next < 0 || next >= rows.value.length)
      return false;

    clearErrors();
    const [row] = rows.value.splice(index, 1);
    rows.value.splice(next, 0, row!);
    commit('discrete');
    status.value = t('Row moved to position {position}.', {position: next + 1});
    return true;
  }

  function position(index: number): 'only' | 'first' | 'last' | 'middle' {
    if (rows.value.length === 1) return 'only';
    if (index === 0) return 'first';
    if (index === rows.value.length - 1) return 'last';
    return 'middle';
  }

  async function focusRow(id: string, column?: string): Promise<void> {
    const row = host.value?.querySelector<HTMLElement>(`[data-row-id="${id}"]`);
    const cell = column
      ? [...(row?.querySelectorAll<HTMLElement>('[data-column]') ?? [])].find(
          (cell) => cell.dataset.column === column
        )
      : row;
    if (!cell) return;

    const field = [
      ...cell.querySelectorAll<HTMLElement>(
        'craft-field, .cp-table-cell-preview'
      ),
    ].find((field) => !field.closest('[hidden]'));
    if (field?.matches('.cp-table-cell-preview')) {
      field.focus();
      return;
    }
    if (field && 'updateComplete' in field) await field.updateComplete;
    const control = field?.querySelector<HTMLElement>('[slot="input"]');
    if (control && 'updateComplete' in control) await control.updateComplete;

    // Skip the help buttons in the field's label row
    const target = control?.matches('input, textarea, select')
      ? control
      : control && firstFocusableWithin(control);
    (target ?? firstFocusableWithin(cell))?.focus();
  }

  /**
   * Controls that clicking anywhere in their cell focuses: text and select
   * controls (which fill their cell, see `.cp-table--editable` in base.css),
   * plus color and icon pickers, checkboxes, and lightswitches.
   */
  const cellFocusControls = [
    'craft-input',
    'craft-input-money',
    'craft-textarea',
    'craft-select',
    'craft-combobox',
    'craft-input-color',
    'craft-checkbox',
    'craft-switch',
    '.cp-table-cell-preview',
  ].join(', ');

  function focusCell(event: MouseEvent): void {
    if (!props.editable || isInteractiveClick(event)) return;
    const cell = event.currentTarget as HTMLElement;
    const control = cell.querySelector<HTMLElement>(cellFocusControls);
    if (!control) return;
    if (control.matches('.cp-table-cell-preview')) {
      control.focus();
      return;
    }
    // Prefer the control's own input (e.g. a color picker's text input over its
    // swatch, or a combobox's textbox over its clear button), unless it's
    // hidden, as with icon pickers. Some controls slot a wrapper around their input.
    const slotted = control.hasAttribute('hidden-input')
      ? null
      : control.querySelector<HTMLElement>(':scope > [slot="input"]');
    const input = slotted?.matches('input, textarea, select')
      ? slotted
      : slotted?.querySelector<HTMLElement>('input, textarea, select');
    (input && input.tabIndex >= 0
      ? input
      : firstFocusableWithin(control)
    )?.focus();
  }

  const textTypes = [
    'singleline',
    'heading',
    'multiline',
    'number',
    'email',
    'url',
  ];

  /** Column types whose cells can't be typed into, so nothing pastes natively. */
  const choiceTypes = ['checkbox', 'lightswitch', 'select'];

  /**
   * Column types that support each feature unless a column says otherwise.
   * Pasted cells only go into column types that can tell whether the text
   * fits (see `pastedValue()`), so dates, times, money, colors, and other
   * structured values are left alone.
   */
  const featureTypes = {
    enterNavigation: textTypes,
    tsvPaste: [...textTypes, ...choiceTypes],
  };

  function compatible(
    key: string,
    feature: 'tsvPaste' | 'enterNavigation'
  ): boolean {
    const column = props.control.props.columns[key];
    if (column?.html) {
      return false;
    }

    return (
      column?.[feature] === true ||
      (column?.[feature] === undefined &&
        featureTypes[feature].includes(column?.type ?? ''))
    );
  }

  /**
   * The value a pasted cell gives a column, or `undefined` when the column
   * can't take it: number columns only take numbers a number input accepts,
   * checkbox and lightswitch columns take yes/no words, and dropdown columns
   * take an enabled option's value or label.
   */
  function pastedValue(
    key: string,
    field: UiNodePayload,
    text: string
  ): UiValue | undefined {
    const trimmed = text.trim();
    switch (props.control.props.columns[key]!.type) {
      case 'number':
        return trimmed === '' ||
          (/^-?(\d+(\.\d+)?|\.\d+)(e[-+]?\d+)?$/i.test(trimmed) &&
            Number.isFinite(Number(trimmed)))
          ? trimmed
          : undefined;
      case 'checkbox':
      case 'lightswitch': {
        const word = trimmed.toLowerCase();
        if (['true', 'yes', 'on', '1', 'x'].includes(word)) return true;
        if (['false', 'no', 'off', '0', ''].includes(word)) return false;
        return undefined;
      }
      case 'select': {
        const options = (
          (field.control?.props.options ?? []) as Array<{
            label?: string;
            value?: UiValue;
            disabled?: boolean;
          }>
        ).filter((option) => !option.disabled);
        return (
          options.find((option) => String(option.value) === trimmed) ??
          options.find(
            (option) => option.label?.toLowerCase() === trimmed.toLowerCase()
          )
        )?.value;
      }
      default:
        return text;
    }
  }

  async function navigate(
    index: number,
    key: string,
    event: KeyboardEvent
  ): Promise<void> {
    if (
      !props.editable ||
      event.defaultPrevented ||
      event.key !== 'Enter' ||
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.isComposing ||
      (event.target as Element).closest('craft-info-icon') ||
      !compatible(key, 'enterNavigation') ||
      disabledCell(rows.value[index]!, key) ||
      props.control.props.columns[key]?.static
    )
      return;

    if (props.control.props.columns[key]?.type === 'multiline') return;

    let next = index + (event.shiftKey ? -1 : 1);
    event.preventDefault();
    event.stopPropagation();
    if (next < 0 || next === rows.value.length) {
      if (!canAdd.value) return;
      clearErrors();
      appendRow(next < 0);
      commit('discrete');
      status.value = t('Row added.');
      next = Math.max(next, 0);
    }
    await nextTick();
    await focusRow(rows.value[next]!.id, key);
  }

  async function paste(
    index: number,
    key: string,
    event: ClipboardEvent
  ): Promise<void> {
    if (
      !props.editable ||
      pending.value ||
      event.defaultPrevented ||
      !compatible(key, 'tsvPaste') ||
      disabledCell(rows.value[index]!, key) ||
      props.control.props.columns[key]?.static
    )
      return;

    const text = event.clipboardData?.getData('text/plain');
    if (
      !text ||
      (!text.includes('\t') &&
        !text.includes('\n') &&
        !choiceTypes.includes(props.control.props.columns[key]!.type))
    )
      return;

    const values = parseTsv(text);
    const start = visibleColumns.value.findIndex(([column]) => column === key);
    event.preventDefault();
    clearErrors();
    for (const [offset, cells] of values.entries()) {
      if (!rows.value[index + offset]) {
        if (!canAdd.value) break;
        appendRow();
      }
      const row = rows.value[index + offset]!;
      for (const [cellIndex, cellText] of cells.entries()) {
        const column = visibleColumns.value[start + cellIndex]?.[0];
        const field = rowCells.value[index + offset]!.get(column ?? '');
        if (
          column &&
          compatible(column, 'tsvPaste') &&
          !disabledCell(row, column) &&
          !props.control.props.columns[column]?.static &&
          field?.control?.mode === 'editable'
        ) {
          const value = pastedValue(column, field, cellText);
          if (value !== undefined) setCell(row, column, value);
        }
      }
    }
    commit('discrete');
    await nextTick();
    await focusRow(
      rows.value[Math.min(index + values.length - 1, rows.value.length - 1)]!
        .id,
      key
    );
  }
</script>

<template>
  <div ref="host" slot="input" class="min-w-0">
    <span role="status" class="sr-only">{{ status }}</span>
    <input
      v-if="editable"
      type="hidden"
      :name="inputName(control.path)"
      value=""
    />
    <div ref="scroller" class="table-control__scroller overflow-x-auto">
      <table
        class="editable cp-table cp-table--editable cp-table--ruled w-full"
        :style="{'--cp-table-stacked-rows': visibleColumns.length}"
      >
        <thead>
          <tr>
            <th
              v-for="[key, column] in columns"
              :key="key"
              scope="col"
              :hidden="column.type === 'hidden'"
              :class="column.class"
              :style="{width: columnWidth(column.width)}"
            >
              <span v-if="column.headingHtml" v-html="column.headingHtml" />
              <template v-else>{{ heading(key) }}</template>
              <span v-if="column.required">({{ t('Required') }})</span>
              <craft-info-icon v-if="column.infoHtml" .disabled="!editable">
                <span v-html="column.infoHtml" />
              </craft-info-icon>
            </th>
            <th
              v-if="
                $slots['row-actions'] ||
                (editable &&
                  (control.props.allowReorder || control.props.allowDelete))
              "
              scope="col"
              class="thin"
            >
              <span class="sr-only">{{ t('Row actions') }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(row, index) in rows"
            :key="row.id"
            v-memo="rowMemo(row, index)"
            :ref="
              (element) =>
                setRowRef(element as HTMLTableRowElement | null, row.id)
            "
            :class="{
              hidden: hiddenRows.has(rowKey(index)),
              'row--dragging': getDragState(row.id).type === 'is-dragging',
            }"
            :hidden="hiddenRows.has(rowKey(index))"
            :data-row-id="row.id"
          >
            <component
              :is="column.type === 'heading' ? 'th' : 'td'"
              v-for="[key, column] in columns"
              :key="key"
              :scope="column.type === 'heading' ? 'row' : undefined"
              :data-column="key"
              :hidden="column.type === 'hidden'"
              :class="[
                column.class,
                {
                  error:
                    !errorsCleared &&
                    control.props.errors?.[rowKey(index)]?.[key],
                  disabled: disabledCell(row, key),
                },
              ]"
              @keydown="navigate(index, key, $event)"
              @paste="paste(index, key, $event)"
              @click="focusCell"
              @focusin="previewsCell(row, index, key) || keepCell(row, key)"
            >
              <DropIndicator :edge="closestEdge(row.id)" contained />
              <input
                v-if="
                  editable &&
                  control.props.includeRowId &&
                  !control.props.columns[rowIdField] &&
                  key === columns[0]?.[0]
                "
                type="hidden"
                :name="inputName([...control.path, rowKey(index), rowIdField])"
                :value="row.value[rowIdField] ?? row.key"
              />
              <template v-if="previewsCell(row, index, key)">
                <div class="cp-table-cell-heading">
                  <span aria-hidden="true">{{
                    heading(key) || t('Value')
                  }}</span>
                  <craft-icon
                    v-if="cellNode(index, key).props.required"
                    name="asterisk"
                    data-color="danger"
                    aria-hidden="true"
                  />
                  <craft-info-icon
                    v-if="column.infoHtml"
                    class="cp-table-cell-info"
                    :label="
                      t('More info about {name}', {
                        name: cellLabel(
                          heading(key) || t('Value'),
                          rowName(row),
                          index
                        ),
                      })
                    "
                  >
                    <span v-html="column.infoHtml" />
                  </craft-info-icon>
                </div>
                <div class="cp-table-cell-preview-wrapper">
                  <component
                    :is="numberCell(index, key) ? 'input' : 'textarea'"
                    class="cp-table-cell-preview"
                    :type="
                      numberCell(index, key)
                        ? cellNode(index, key).control!.props.inputType
                        : undefined
                    "
                    :rows="numberCell(index, key) ? undefined : 1"
                    :min="cellNode(index, key).control!.props.min"
                    :max="cellNode(index, key).control!.props.max"
                    :step="cellNode(index, key).control!.props.step"
                    :inputmode="cellNode(index, key).control!.props.inputMode"
                    :name="inputName(cellNode(index, key).control!.path)"
                    :aria-label="previewLabel(row, index, key)"
                    :aria-required="
                      cellNode(index, key).props.required ? 'true' : undefined
                    "
                    :placeholder="
                      cellNode(index, key).control!.props.placeholder as
                        | string
                        | undefined
                    "
                    :value="String(row.value[key] ?? '')"
                    @focus="activateCell(row, key)"
                    @input="previewInput(index, key, $event)"
                  />
                </div>
              </template>
              <TableCell
                v-else-if="rowCells[index]!.has(key)"
                :node="rowCells[index]!.get(key)!"
                :heading="heading(key)"
                :info-html="column.infoHtml as string | undefined"
                :invalid="
                  Boolean(
                    !errorsCleared &&
                    control.props.errors?.[rowKey(index)]?.[key]
                  )
                "
                :value="row.value[key]"
                :label="cellLabel(heading(key), rowName(row), index)"
                :narrow-label="
                  heading(key)
                    ? undefined
                    : cellLabel(t('Value'), rowName(row), index)
                "
                :editable="
                  editable && !disabledCell(row, key) && !column.static
                "
                :values="effectiveValues"
                :errors="errors ?? []"
                :touched-paths="effectiveTouched"
                :ui-scope="uiScope ?? []"
                :ui-refreshable="Boolean(uiRefreshable)"
                @update:value="
                  (value, kind) => updateCell(index, key, value, kind)
                "
                @change="commit($event.kind, $event.path)"
              />
              <template v-else>
                <div class="cp-table-cell-heading">
                  {{ heading(key) || t('Value') }}
                  <craft-info-icon
                    v-if="column.infoHtml"
                    class="cp-table-cell-info"
                    :label="
                      t('More info about {name}', {
                        name: cellLabel(
                          heading(key) || t('Value'),
                          rowName(row),
                          index
                        ),
                      })
                    "
                    .disabled="!editable"
                  >
                    <span v-html="column.infoHtml" />
                  </craft-info-icon>
                </div>
                <span
                  v-if="column.type === 'html' || column.html"
                  v-html="String(row.value[key] ?? '')"
                />
                <span v-else>{{ row.value[key] }}</span>
              </template>
            </component>
            <td
              v-if="
                $slots['row-actions'] ||
                (editable &&
                  (control.props.allowReorder || control.props.allowDelete))
              "
              class="thin row-actions"
            >
              <DropIndicator :edge="closestEdge(row.id)" contained />
              <div class="flex items-center justify-end gap-xs">
                <slot
                  name="row-actions"
                  :row="row"
                  :index="index"
                  :row-key="rowKey(index)"
                />
                <craft-reorder-button
                  v-if="
                    editable &&
                    control.props.allowReorder &&
                    !control.props.staticRows
                  "
                  :label="
                    rowName(row)
                      ? t('Reorder {name}', {name: rowName(row)})
                      : t('Reorder row {row}', {row: index + 1})
                  "
                  :position="position(index)"
                  :ref="
                    (element: unknown) =>
                      setHandleRef(element as HTMLElement | null, row.id)
                  "
                  .disabled="!canReorder"
                  @craft-reorder="reorder(index, $event)"
                />
                <craft-button
                  v-if="editable && control.props.allowDelete"
                  type="button"
                  icon="xmark"
                  variant="plain"
                  size="small"
                  .disabled="!canDelete"
                  :aria-label="
                    rowName(row)
                      ? t('Delete {name}', {name: rowName(row)})
                      : t('Delete row {row}', {row: index + 1})
                  "
                  @click="deleteRow(index)"
                />
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <craft-button
      v-if="editable && !control.props.staticRows && control.props.allowAdd"
      data-add-row
      type="button"
      icon="plus"
      variant="dashed"
      class="w-full"
      .disabled="!canAdd"
      @click="addRow"
    >
      {{ control.props.addRowLabel ?? t('Add a row') }}
    </craft-button>
  </div>
</template>

<style scoped>
  .table-control__scroller {
    container: cp-editable-table / inline-size;
    margin-inline: calc(var(--cp-scroll-bleed, 0px) * -1);
    padding-inline: var(--cp-scroll-bleed, 0px);
    scroll-padding-inline: var(--cp-scroll-bleed, 0px);
  }

  .row--dragging {
    opacity: 0.4;
  }

  /* Flex items size their text at their own width, as the controls' textareas do, so the table sizes their columns alike */
  .cp-table-cell-preview-wrapper {
    display: flex;
  }

  .cp-table-cell-preview {
    font-variant-numeric: tabular-nums;

    @media (pointer: none), (pointer: coarse) {
      font-size: 1rem;
    }
  }

  textarea.cp-table-cell-preview {
    field-sizing: content;
    max-block-size: calc(30lh + 2 * var(--_input-padding-block));
    overflow-y: auto;
    resize: none;
  }

  /* Number inputs fill their cells as `craft-input` does */
  input.cp-table-cell-preview {
    flex-grow: 1;
    min-block-size: var(--c-input-height, var(--c-size-control-md));
    appearance: none;
    background-color: transparent;
  }

  .cp-table-cell-heading:has(+ .cp-table-cell-preview-wrapper) {
    margin-block-end: var(--_cell-label-gap, 0);
    padding-block-start: var(--_cell-label-padding-block-start);
    padding-inline: var(--_cell-label-padding-inline);
  }

  td:has(> .cp-table-cell-preview-wrapper) {
    --_cell-label-padding-block-start: inherit;
    --_cell-label-padding-inline: inherit;
    --_cell-label-gap: inherit;
    padding: 0;
    cursor: text;
  }

  /* Row action buttons sit as close to the cell edge as the money input's clear button */
  .row-actions {
    padding-inline: var(--c-spacing-xs);
  }

  @container cp-editable-table (width < 25rem) {
    .row-actions > div {
      flex-direction: column;
    }

    :is(th, td):not(:nth-child(1 of :not([hidden])), .row-actions)
      > .drop-indicator--top,
    :is(th, td):not(
        :nth-last-child(1 of :not([hidden], .row-actions)),
        .row-actions
      )
      > .drop-indicator--bottom {
      display: none;
    }
  }
</style>
