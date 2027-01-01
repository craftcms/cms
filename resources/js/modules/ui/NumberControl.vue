<script setup lang="ts">
  import {t} from '@craftcms/ui/utilities/translate';
  import '@craftcms/ui/components/select/select';
  import {computed} from 'vue';
  import {inputName, isRecord} from './runtime';
  import TextControl from './TextControl.vue';
  import type {
    UiChangeKind,
    UiControlPayload,
    TextControlProps,
    UiValue,
  } from './types';

  defineOptions({inheritAttrs: false});

  /**
   * A number formatted for its locale, such as `1,999.5` in `en-US`, or a raw
   * number held with a unit.
   */
  type NumberValue = {value: string | null; locale?: string; unit?: string};
  type NumberUnit = {label: string; value: string};

  const props = defineProps<{
    control: UiControlPayload<
      TextControlProps & {units?: NumberUnit[]; unitLabel?: string}
    >;
    value: UiValue;
    label?: string;
    editable: boolean;
    invalid: boolean;
    required: boolean;
  }>();
  const emit = defineEmits<{
    (
      event: 'update:value',
      value: string | NumberValue,
      kind?: UiChangeKind
    ): void;
  }>();

  // Without a locale, the control is a native number input holding the raw
  // number. With one, it's a text input holding the number formatted for that
  // locale, posted alongside it. A bare number is still raw.
  const locale = computed(() => {
    if (!props.control.props.locale || !isRecord(props.value)) {
      return undefined;
    }

    if (typeof props.value.locale === 'string') {
      return props.value.locale;
    }

    // A raw number held with a unit, such as a bare number after its first
    // edit, stays raw. With units, every record without a locale is raw, even
    // one that gets the first unit by default.
    return 'unit' in props.value || props.control.props.units
      ? undefined
      : props.control.props.locale;
  });
  // With units, the value is always held as `value` and `unit` keys, and the
  // first unit is chosen by default.
  const units = computed(() => props.control.props.units ?? null);
  const unit = computed(() => {
    if (!units.value) {
      return undefined;
    }

    const current = isRecord(props.value) ? props.value.unit : undefined;

    return units.value.some((option) => option.value === current)
      ? (current as string)
      : units.value[0]?.value;
  });
  const keyed = computed(() => !!locale.value || !!units.value);
  const text = computed(() =>
    isRecord(props.value) ? (props.value.value ?? null) : props.value
  );
  const inputControl = computed(() =>
    keyed.value
      ? {...props.control, path: [...props.control.path, 'value']}
      : props.control
  );

  /**
   * Drops what can't be part of a formatted number as it's typed, as a native
   * number input would: anything but digits, spaces, separators, minus signs
   * and direction marks. The caret stays put.
   */
  function onInput(event: Event): void {
    const input = event.target;
    if (!locale.value || !(input instanceof HTMLInputElement)) {
      return;
    }

    const value = input.value;
    const start = input.selectionStart;
    let caret = start;
    let filtered = '';
    let index = 0;

    for (const char of value) {
      if (
        /[\p{Nd}\p{Zs}.,'’\u066b\u066c\u061c\u200e\u200f\u2212-]/u.test(char)
      ) {
        filtered += char;
      } else if (caret !== null && start !== null && index < start) {
        caret -= char.length;
      }

      index += char.length;
    }

    if (filtered !== value) {
      input.value = filtered;
      if (caret !== null) {
        input.setSelectionRange(caret, caret);
      }
    }
  }

  function numberValue(value: string | null, unitValue?: string): NumberValue {
    return {
      // An empty number is reported as the server sends it, so populating the
      // field on load doesn't read as an edit.
      value: value === '' ? null : value,
      ...(locale.value ? {locale: locale.value} : {}),
      ...(unitValue ? {unit: unitValue} : {}),
    };
  }

  function onUpdate(value: string, kind?: UiChangeKind): void {
    emit(
      'update:value',
      keyed.value ? numberValue(value, unit.value) : value,
      kind
    );
  }

  function onUnitChange(event: Event): void {
    const select = event.target;
    if (!(select instanceof HTMLSelectElement)) {
      return;
    }

    emit(
      'update:value',
      numberValue(
        text.value === null || text.value === undefined
          ? null
          : String(text.value),
        select.value
      ),
      'discrete'
    );
  }
</script>

<template>
  <TextControl
    v-bind="$attrs"
    :control="inputControl"
    :value="keyed ? text : value"
    :label="label"
    :editable="editable"
    :invalid="invalid"
    :required="required"
    @input="onInput"
    @update:value="onUpdate"
  />
  <!-- Beside the input, in the field's suffix slot, so the input keeps the
       field's label. -->
  <craft-select
    v-if="units && units.length > 1"
    slot="suffix"
    class="ms-xs"
    :label="control.props.unitLabel ?? t('Unit')"
    label-sr-only
    .disabled="!editable"
  >
    <select
      slot="input"
      :name="editable ? `${inputName(control.path)}[unit]` : ''"
      :disabled="!editable"
      @change="onUnitChange"
    >
      <option
        v-for="option in units"
        :key="option.value"
        :value="option.value"
        :selected="option.value === unit"
      >
        {{ option.label }}
      </option>
    </select>
  </craft-select>
  <input
    v-if="editable && units && units.length === 1"
    type="hidden"
    :name="`${inputName(control.path)}[unit]`"
    :value="unit"
  />
  <input
    v-if="editable && locale"
    type="hidden"
    :name="`${inputName(control.path)}[locale]`"
    :value="locale"
  />
</template>
