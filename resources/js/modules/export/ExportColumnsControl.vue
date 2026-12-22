<script setup lang="ts">
  /**
   * An export plan's columns, or the fields of a column's nested elements: a
   * table whose columns of nested elements, such as a Matrix field, each have
   * a button that opens their own fields in a slideout.
   *
   * When the source spans several field layouts, such as a section's entry
   * types, a field's Export As setting and mask are set per layout, in its
   * row's `layouts` value: in a slideout when the field is in several layouts,
   * or in a dropdown when it's in one, or while the table is filtered to one.
   */
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/select/select';
  import {t} from '@craftcms/ui/utilities/translate';
  import {
    computed,
    nextTick,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
  } from 'vue';
  import TableControl from '@/modules/ui/TableControl.vue';
  import {inputName} from '@/modules/ui/runtime';
  import type {TableControlProps, TableValue} from '@/modules/ui/table/types';
  import type {
    UiChangeKind,
    UiControlPayload,
    UiPayload,
    UiValue,
    UiValues,
  } from '@/modules/ui/types';
  import {openNestedColumns} from './nested-columns-slideout';

  type Rows = Record<string, UiValues>;
  type Option = {label: string; value: string};
  type LayoutSetting = 'exportAs' | 'mask';
  /** A row's Export As setting and mask for each field layout it's in. */
  type LayoutValues = Record<string, Partial<Record<LayoutSetting, string>>>;
  type LayoutRow = {
    /** The UIDs of the layouts the row's field is in. */
    layouts: string[];
    /** Which layouts the field is in, unless every layout has it. */
    usedIn: string | null;
    exportAs: Record<string, Option[]> | null;
    mask: Record<string, Option[]>;
  };
  type ExportColumnsProps = TableControlProps & {
    /** The slideout title of each row whose nested fields can be chosen. */
    nestedRows: Record<string, string>;
    nestedUrl: string;
    nestedRequest: UiValues & {path: string[]};
    layoutRows: Record<string, LayoutRow> | [];
    /** The field layouts and their wording, when there are several. */
    layouts: {
      names: Option[];
      owner: string;
      allLabel: string;
      help: string;
      varies: string;
    } | null;
    layoutSettingsUrl: string | null;
  };

  const props = defineProps<{
    control: UiControlPayload<ExportColumnsProps>;
    value: Rows;
    editable: boolean;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    uiScope?: string[];
    uiRefreshable?: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'update:value', value: Rows, kind: UiChangeKind): void;
  }>();

  const helpId = useId();
  const statusId = useId();
  const filterSelect = useTemplateRef<HTMLSelectElement>('filterSelect');

  /**
   * The rows the server built. A refresh keeps the values the form already
   * holds, so after the source changes, rows of columns it no longer has are
   * dropped.
   */
  const rowKeys = computed(
    () => new Set((props.control.uis ?? []).map((ui) => ui.scope.at(-1)))
  );
  const rows = computed<Rows>(() =>
    Object.fromEntries(
      Object.entries(props.value ?? {}).filter(([key]) =>
        rowKeys.value.has(key)
      )
    )
  );

  watch(
    () => Object.keys(props.value ?? {}).some((key) => !rowKeys.value.has(key)),
    (stale) => {
      if (stale && props.editable) {
        emit('update:value', rows.value, 'discrete');
      }
    },
    {immediate: true}
  );

  /** The field layout whose columns are listed, or '' for all of them. */
  const filter = shallowRef('');
  const layouts = computed(() => props.control.props.layouts);
  const filterName = computed(
    () =>
      layouts.value?.names.find((layout) => layout.value === filter.value)
        ?.label ?? ''
  );

  // A source that changes can leave the filter on a layout it no longer has.
  watch(layouts, (current) => {
    if (!current?.names.some((layout) => layout.value === filter.value)) {
      filter.value = '';
    }
  });

  function layoutRow(key: string): LayoutRow | undefined {
    return (props.control.props.layoutRows as Record<string, LayoutRow>)?.[key];
  }

  /** Columns every element has are in every layout. */
  function inFilter(key: string): boolean {
    return (
      !filter.value || layoutRow(key)?.layouts.includes(filter.value) !== false
    );
  }

  const shownCount = computed(
    () => Object.keys(rows.value).filter(inFilter).length
  );

  /** Hides the other layouts' rows, and turns reordering off, while filtered. */
  const tableControl = computed<UiControlPayload<ExportColumnsProps>>(() =>
    filter.value
      ? {
          ...props.control,
          props: {
            ...props.control.props,
            allowReorder: false,
            hiddenRows: [
              ...(props.control.props.hiddenRows ?? []),
              ...Object.keys(rows.value).filter((key) => !inFilter(key)),
            ],
          },
        }
      : props.control
  );

  const notice = computed(() =>
    filter.value
      ? t(
          'Showing the {count, number} {count, plural, =1{column} other{columns}} {layout} uses. All {total, number} columns are still exported, for every {owner}. Reordering is off while filtered.',
          {
            count: shownCount.value,
            layout: filterName.value,
            total: Object.values(rows.value).filter(
              (row) => !props.control.props.columns.include || row.include
            ).length,
            owner: layouts.value?.owner ?? '',
          }
        )
      : ''
  );

  async function showAll(): Promise<void> {
    filter.value = '';
    await nextTick();
    filterSelect.value?.focus();
  }

  // Submit these inside their row so the form keeps the table's column order.
  function rowInputs(key: string) {
    const row = rows.value[key];
    return (['nested', 'layouts'] as const).flatMap((name) =>
      row?.[name]
        ? hiddenInputs(inputName([...props.control.path, key, name]), row[name])
        : []
    );
  }

  function update(value: TableValue): void {
    if (!value || Array.isArray(value)) return;

    emit('update:value', value as Rows, 'discrete');
  }

  async function chooseFields(key: string, event: Event): Promise<void> {
    const {nestedUrl, nestedRequest, nestedRows} = props.control.props;

    await openNestedColumns({
      url: nestedUrl,
      request: {...nestedRequest, path: [...nestedRequest.path, key]},
      nested: (rows.value[key]?.nested ?? {}) as UiValues,
      title: nestedRows[key] ?? '',
      editable: props.editable,
      opener: event.currentTarget as HTMLElement,
      apply: (nested) =>
        emit(
          'update:value',
          {...rows.value, [key]: {...rows.value[key], nested}},
          'discrete'
        ),
    });
  }

  function settingLabel(setting: LayoutSetting): string {
    return setting === 'mask' ? t('Mask') : t('Export As');
  }

  function layoutValues(key: string): LayoutValues {
    return (rows.value[key]?.layouts ?? {}) as LayoutValues;
  }

  /**
   * The layouts a row's setting cell covers: the filter's, or every layout
   * the row's field is in, of those that offer the setting.
   */
  function cellLayouts(key: string, setting: LayoutSetting): string[] {
    const row = layoutRow(key);
    const options = row?.[setting];
    if (!row || !options) return [];

    if (!filter.value) return row.layouts;
    return filter.value in options ? [filter.value] : [];
  }

  function options(key: string, setting: LayoutSetting, uid: string): Option[] {
    return layoutRow(key)?.[setting]?.[uid] ?? [];
  }

  function setLayoutValue(
    key: string,
    setting: LayoutSetting,
    uid: string,
    value: string
  ): void {
    const current = layoutValues(key);
    emit(
      'update:value',
      {
        ...rows.value,
        [key]: {
          ...rows.value[key],
          layouts: {...current, [uid]: {...current[uid], [setting]: value}},
        },
      },
      'discrete'
    );
  }

  async function setPerLayout(
    key: string,
    setting: LayoutSetting,
    event: Event
  ): Promise<void> {
    const {layoutSettingsUrl, nestedRequest} = props.control.props;
    const column = String(rows.value[key]?.column ?? key);

    await openNestedColumns({
      url: layoutSettingsUrl ?? '',
      request: {
        type: nestedRequest.type,
        settings: nestedRequest.settings,
        readOnly: nestedRequest.readOnly,
        path: [key],
        setting,
        layouts: layoutValues(key) as UiValues,
      },
      result: 'layouts',
      title: t('{setting} of {column} per {layout}', {
        setting: settingLabel(setting),
        column,
        layout: layouts.value?.owner ?? '',
      }),
      editable: props.editable,
      opener: event.currentTarget as HTMLElement,
      apply: (value) =>
        emit(
          'update:value',
          {...rows.value, [key]: {...rows.value[key], layouts: value}},
          'discrete'
        ),
    });
  }

  function hiddenInputs(
    name: string,
    value: UiValue
  ): Array<{name: string; value: string}> {
    if (Array.isArray(value) || (value !== null && typeof value === 'object')) {
      return Object.entries(value).flatMap(([key, child]) =>
        hiddenInputs(`${name}[${key}]`, child)
      );
    }
    return [
      {
        name,
        value:
          value === true ? '1' : value === false ? '0' : String(value ?? ''),
      },
    ];
  }
</script>

<template>
  <div class="min-w-0 flex flex-col gap-sm">
    <template v-if="layouts">
      <p :id="helpId" class="export-columns__help m-0">{{ layouts.help }}</p>
      <craft-select :label="t('Show columns for')" class="self-start" small>
        <select
          ref="filterSelect"
          slot="input"
          v-model="filter"
          :aria-describedby="filter ? statusId : undefined"
        >
          <option value="">{{ layouts.allLabel }}</option>
          <option
            v-for="layout in layouts.names"
            :key="layout.value"
            :value="layout.value"
          >
            {{ layout.label }}
          </option>
        </select>
      </craft-select>
      <div
        :class="{
          'export-columns__notice flex flex-wrap items-center gap-x-md gap-y-xs':
            filter,
        }"
      >
        <span :id="statusId" role="status">{{ notice }}</span>
        <craft-button
          v-if="filter"
          type="button"
          size="small"
          variant="plain"
          @click="showAll"
          >{{ t('Show all columns') }}</craft-button
        >
      </div>
    </template>
    <TableControl
      :control="tableControl"
      :value="rows"
      :editable="editable"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :ui-scope="uiScope"
      :ui-refreshable="uiRefreshable"
      :described-by="layouts ? helpId : undefined"
      @update:value="update"
    >
      <template #cell="{rowKey, columnKey, disabled}">
        <template v-if="layoutRow(rowKey)">
          <p
            v-if="columnKey === 'column' && layoutRow(rowKey)!.usedIn"
            class="export-columns__used-in m-0"
          >
            {{ layoutRow(rowKey)!.usedIn }}
          </p>
          <template
            v-else-if="columnKey === 'exportAs' || columnKey === 'mask'"
          >
            <craft-button
              v-if="cellLayouts(rowKey, columnKey).length > 1"
              type="button"
              size="small"
              variant="dashed"
              .disabled="disabled"
              aria-haspopup="dialog"
              :aria-label="
                t('Set {setting} of {column} per {layout}. {varies}', {
                  varies: layouts?.varies ?? '',
                  setting: settingLabel(columnKey),
                  column: rows[rowKey]?.column ?? rowKey,
                  layout: layouts?.owner ?? '',
                })
              "
              @click="setPerLayout(rowKey, columnKey, $event)"
              >{{ layouts?.varies }}</craft-button
            >
            <craft-select
              v-else-if="cellLayouts(rowKey, columnKey).length === 1"
              :label="
                t('{heading}, {name}', {
                  heading: settingLabel(columnKey),
                  name: rows[rowKey]?.column ?? rowKey,
                })
              "
              label-sr-only
            >
              <select
                slot="input"
                :disabled="!editable || disabled"
                :value="
                  layoutValues(rowKey)[cellLayouts(rowKey, columnKey)[0]!]?.[
                    columnKey
                  ]
                "
                @change="
                  setLayoutValue(
                    rowKey,
                    columnKey,
                    cellLayouts(rowKey, columnKey)[0]!,
                    ($event.target as HTMLSelectElement).value
                  )
                "
              >
                <option
                  v-for="option in options(
                    rowKey,
                    columnKey,
                    cellLayouts(rowKey, columnKey)[0]!
                  )"
                  :key="option.value"
                  :value="option.value"
                >
                  {{ option.label }}
                </option>
              </select>
            </craft-select>
          </template>
        </template>
      </template>
      <template #row-actions="{row, rowKey}">
        <template v-if="editable">
          <input
            v-for="input in rowInputs(rowKey)"
            :key="input.name"
            type="hidden"
            :name="input.name"
            :value="input.value"
          />
        </template>
        <craft-button
          v-if="rowKey in control.props.nestedRows"
          type="button"
          size="small"
          :icon="editable ? 'pencil' : 'eye'"
          :aria-label="
            editable
              ? t('Choose fields for {column}', {column: row.value.column})
              : t('View fields for {column}', {column: row.value.column})
          "
          @click="chooseFields(rowKey, $event)"
        >
          {{ editable ? t('Choose fields') : t('View fields') }}
        </craft-button>
      </template>
    </TableControl>
  </div>
</template>

<style scoped>
  .export-columns__used-in {
    font-weight: normal;
    font-size: var(--c-text-sm, 0.75rem);
    color: var(--c-text-quiet);
  }

  .export-columns__notice {
    padding-block: var(--c-spacing-sm);
    padding-inline: var(--c-spacing-md);
    border-radius: var(--c-radius-md, 0.375rem);
    background-color: var(--c-color-neutral-fill-quiet);
    color: var(--c-color-neutral-on-quiet);
  }
</style>
