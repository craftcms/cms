<script setup lang="ts">
  /**
   * An export plan's columns, or the fields of a column's nested elements: a
   * table whose columns of nested elements, such as a Matrix field, each have
   * a button that opens their own fields in a slideout.
   */
  import '@craftcms/ui/components/button/button';
  import {t} from '@craftcms/ui/utilities/translate';
  import {computed, watch} from 'vue';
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
  type ExportColumnsProps = TableControlProps & {
    /** The slideout title of each row whose nested fields can be chosen. */
    nestedRows: Record<string, string>;
    nestedUrl: string;
    nestedRequest: UiValues & {path: string[]};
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

  // A row's nested fields aren't in its cells, so the form gets them from here.
  const nestedInputs = computed(() =>
    Object.entries(rows.value).flatMap(([key, row]) =>
      row.nested
        ? hiddenInputs(
            inputName([...props.control.path, key, 'nested']),
            row.nested
          )
        : []
    )
  );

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
  <div class="min-w-0">
    <template v-if="editable"
      ><input
        v-for="input in nestedInputs"
        :key="input.name"
        type="hidden"
        :name="input.name"
        :value="input.value"
    /></template>
    <TableControl
      :control="control"
      :value="rows"
      :editable="editable"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :ui-scope="uiScope"
      :ui-refreshable="uiRefreshable"
      @update:value="update"
    >
      <template #row-actions="{row, rowKey}">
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
