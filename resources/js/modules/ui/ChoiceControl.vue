<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/button-group/button-group';
  import '@craftcms/ui/components/checkbox/checkbox';
  import '@craftcms/ui/components/checkbox-group/checkbox-group';
  import '@craftcms/ui/components/checkbox-select/checkbox-select';
  import type CraftCheckboxSelect from '@craftcms/ui/components/checkbox-select/checkbox-select';
  import type {CheckboxSelectOption} from '@craftcms/ui/components/checkbox-select/checkbox-select';
  import '@craftcms/ui/components/icon/icon';
  import '@craftcms/ui/components/indicator/indicator';
  import '@craftcms/ui/components/info-icon/info-icon';
  import '@craftcms/ui/components/input/input';
  import '@craftcms/ui/components/radio/radio';
  import '@craftcms/ui/components/radio-group/radio-group';
  import '@craftcms/ui/components/select/select';
  import {t} from '@craftcms/ui/utilities/translate';
  import {computed, inject, nextTick, ref, useId, watch} from 'vue';
  import type {UiControlPayload, UiValue} from './types';
  import {
    FieldLabelSrOnly,
    inputName,
    scopedId,
    UiFieldIdScope,
  } from './runtime';

  type ChoiceValue = boolean | number | string;
  type ChoicePresentation = CraftCms.Cms.Ui.Enums.ChoicePresentation;
  type ChoiceOption = {
    label: string;
    labelHtml?: string;
    /**
     * Trusted HTML the person can ask for, such as optional context, shown in
     * a toggletip beside a checkbox or radio label.
     */
    info?: string;
    /** Trusted HTML needed to choose, shown below a checkbox or radio label. */
    helpText?: string;
    /**
     * Icon name. A button renders it in place of the label; a checkbox or
     * radio shows it before the label, tinted with `color`.
     */
    icon?: string;
    /** Shown before a checkbox or radio label: tints the icon, or as a dot. */
    color?: string;
    /** A value someone added themselves, when custom options are allowed. */
    custom?: boolean;
    value: ChoiceValue;
    disabled?: boolean;
    /**
     * Heads a run of consecutive options sharing it, as an `<optgroup>` when
     * presented as a select. Other presentations ignore it.
     */
    group?: string | null;
    /**
     * Illustration of the choice. Radios with one are shown as cards, with the
     * illustration above the label: an image `src`, or inline `svg` markup,
     * colored with the `--c-illustration-*` tokens, so it follows the theme
     * and the selected state.
     * `aspectRatio` maps to the CSS property of the same name.
     */
    thumbnail?: {
      src?: string;
      svg?: string;
      width?: number;
      height?: number;
      aspectRatio?: string;
    };
  };
  type ChoiceControlProps = {
    options: ChoiceOption[];
    multiple: boolean;
    presentation: ChoicePresentation;
    /** Absent means a button with an icon shows only the icon. */
    iconsOnly?: false;
    /** Label for the “All” checkbox; absent when there isn't one. */
    allLabel?: string;
    /** What “All” posts in `singleValue` mode. */
    allValue?: string;
    allMode?: 'singleValue' | 'eachValue';
    sortable?: boolean;
    /**
     * Label for the leading blank option. Defaults to “Select…” when required,
     * or an empty label otherwise; `false` omits the blank option.
     */
    placeholder?: string | false;
    /**
     * Whether people can add their own options. Options marked `custom` are
     * values added that way. Checkboxes and radios only.
     */
    allowCustom?: true;
    /** The select's `autocomplete` token, such as `country`. Select presentation only. */
    autocomplete?: string;
  };

  const props = defineProps<{
    control: UiControlPayload<ChoiceControlProps>;
    value: UiValue;
    label?: string;
    editable: boolean;
    invalid: boolean;
    required: boolean;
  }>();
  const emitEvent = defineEmits<{
    (event: 'update:value', value: string | string[]): void;
  }>();

  /** The value this control last emitted, which comes back as its value. */
  let emittedValue: string | undefined;

  function valueKey(value: unknown): string {
    return Array.isArray(value)
      ? `[${value.map(String).join('\0')}]`
      : String(value ?? '');
  }

  function emit(event: 'update:value', value: string | string[]): void {
    emittedValue = valueKey(value);
    emitEvent(event, value);
  }
  const fieldLabelSrOnly = inject(FieldLabelSrOnly, undefined);
  const id = useId();
  const fieldIdScope = inject(UiFieldIdScope, undefined);

  /**
   * The name the radios post under. Radios with the same name in a form are
   * one group, so where a field renders more than once in a form, such as on
   * each side of the Compare screen, each copy's radios are scoped apart.
   */
  const radioName = computed(() =>
    scopedId(fieldIdScope, inputName(props.control.path))
  );

  /** Whether a button shows only its option's icon, named by the label. */
  function iconOnly(option: ChoiceOption): boolean {
    return option.icon !== undefined && props.control.props.iconsOnly !== false;
  }

  /**
   * A leading blank keeps an unset value from looking like the first real
   * option. Required controls disable it as a prompt, rather than offering
   * an empty choice. Multi-selects and options with an empty value already
   * represent the empty state. `Choice::withoutPlaceholder()` opts out for
   * settings that always hold a value.
   *
   * `UI\Controls\Choice::selectOptions()` mirrors this for the HTML fallback.
   */
  const selectOptions = computed<ChoiceOption[]>(() => {
    const options = props.control.props.options;
    const placeholder = props.control.props.placeholder;

    if (
      props.control.props.multiple ||
      placeholder === false ||
      options.some((option) => inputValue(option.value) === '')
    ) {
      return options;
    }

    return [
      {
        label: placeholder ?? (props.required ? t('Select…') : ''),
        value: '',
        disabled: props.required,
      },
      ...options,
    ];
  });

  /**
   * The select's options in runs, one per `group` in the order they appear;
   * an ungrouped run has no label and renders without an `<optgroup>`. A run
   * is keyed by its label and first option rather than its position.
   */
  const selectGroups = computed(() =>
    selectOptions.value.reduce<
      Array<{key: string; label: string | null; options: ChoiceOption[]}>
    >((groups, option) => {
      const label = option.group ?? null;
      const last = groups.at(-1);

      if (last && last.label === label) {
        last.options.push(option);
      } else {
        groups.push({
          key: JSON.stringify([label, inputValue(option.value)]),
          label,
          options: [option],
        });
      }

      return groups;
    }, [])
  );

  function inputValue(value: UiValue): string {
    return value === true ? '1' : value === false ? '' : String(value ?? '');
  }

  const selectedValues = computed(() => {
    const values =
      props.control.props.multiple && Array.isArray(props.value)
        ? props.value
        : [props.value];

    return new Set(values.map(inputValue));
  });

  const selectedOptions = computed(() =>
    props.control.props.options.filter((option) => selected(option.value))
  );

  function selected(value: ChoiceValue): boolean {
    return selectedValues.value.has(inputValue(value));
  }

  function onSelect(event: Event): void {
    if (!(event.target instanceof HTMLSelectElement)) {
      throw new TypeError('Expected a select event target.');
    }

    const select = event.target;
    emit(
      'update:value',
      props.control.props.multiple
        ? Array.from(select.selectedOptions, (option) => option.value)
        : select.value
    );
  }

  type CustomOption = {key: number; text: string; checked: boolean};

  const customCheckboxes = computed(
    () =>
      props.control.props.allowCustom === true &&
      props.control.props.multiple &&
      props.control.props.presentation === 'checkboxes'
  );

  const customRadio = computed(
    () =>
      props.control.props.allowCustom === true &&
      !props.control.props.multiple &&
      props.control.props.presentation === 'radios'
  );

  /** The options shown as checkboxes or radios; custom ones get their own rows. */
  const choiceOptions = computed(() =>
    customCheckboxes.value || customRadio.value
      ? props.control.props.options.filter((option) => !option.custom)
      : props.control.props.options
  );

  const savedCustomRadioOption = props.control.props.options.find(
    (option) => option.custom && selected(option.value)
  );
  const customRadioText = ref(
    savedCustomRadioOption ? inputValue(savedCustomRadioOption.value) : ''
  );
  const customRadioSelected = ref(savedCustomRadioOption !== undefined);
  const customRadioId = `${id}-custom`;

  function onCustomRadioChecked(): void {
    customRadioSelected.value = true;
    emit('update:value', customRadioText.value);
  }

  function onCustomRadioInput(event: Event): void {
    customRadioText.value = (event.target as HTMLInputElement).value;

    if (customRadioSelected.value) {
      emit('update:value', customRadioText.value);
    }
  }

  let customOptionKey = 0;
  const customOptions = ref<CustomOption[]>(
    props.control.props.options
      .filter((option) => option.custom && selected(option.value))
      .map((option) => ({
        key: customOptionKey++,
        text: inputValue(option.value),
        checked: true,
      }))
  );
  const customOptionInputs = new Map<number, HTMLInputElement>();

  // A value written from outside, such as one copied from another version,
  // can hold different custom options than the rows show. The control's own
  // edits come back as its value too, and leave the rows as they are.
  watch(
    () => props.value,
    () => {
      const ownEdit = valueKey(props.value) === emittedValue;
      // Each emitted value comes back once, so a later write of the same
      // value, such as an Undo, comes from outside.
      emittedValue = undefined;

      if (ownEdit) {
        return;
      }

      if (props.control.props.sortable === true) {
        showSelectedInValueOrder();
      }

      const choiceValues = new Set(
        choiceOptions.value.map((option) => inputValue(option.value))
      );

      if (customCheckboxes.value) {
        const custom = currentValues().filter(
          (value) => !choiceValues.has(value)
        );
        const shown = customOptions.value
          .filter((option) => option.checked && option.text !== '')
          .map((option) => option.text);

        if (custom.join('\0') !== shown.join('\0')) {
          customOptions.value = custom.map((text) => ({
            key: customOptionKey++,
            text,
            checked: true,
          }));
        }
      } else if (customRadio.value) {
        const value = props.value ?? '';

        if (typeof value !== 'string') {
          return;
        }

        if (choiceValues.has(value)) {
          customRadioSelected.value = false;
        } else if (value !== '') {
          customRadioText.value = value;
          customRadioSelected.value = true;
        } else {
          customRadioText.value = '';
          customRadioSelected.value = false;
        }
      }
    }
  );
  const addOptionButton = ref<HTMLElement | null>(null);

  function customOptionId(option: CustomOption): string {
    return `${id}-custom-${option.key}`;
  }

  /** Emits the checked options followed by the checked custom options' text. */
  function emitCheckboxes(values: string[]): void {
    const choiceValues = new Set(
      choiceOptions.value.map((option) => inputValue(option.value))
    );

    emit('update:value', [
      ...values.filter((value) => choiceValues.has(value)),
      ...customOptions.value
        .filter((option) => option.checked && option.text !== '')
        .map((option) => option.text),
    ]);
  }

  function currentValues(): string[] {
    return Array.isArray(props.value) ? props.value.map(inputValue) : [];
  }

  async function addCustomOption(): Promise<void> {
    const option = {key: customOptionKey++, text: '', checked: true};
    customOptions.value.push(option);
    await nextTick();
    customOptionInputs.get(option.key)?.focus();
  }

  async function onCustomOptionChecked(
    option: CustomOption,
    event: Event
  ): Promise<void> {
    option.checked = (event.target as HTMLInputElement).checked;

    if (!option.checked && option.text === '') {
      customOptions.value = customOptions.value.filter(
        (other) => other.key !== option.key
      );
      customOptionInputs.delete(option.key);
      await nextTick();
      addOptionButton.value?.focus();
      return;
    }

    emitCheckboxes(currentValues());

    if (option.checked) {
      await nextTick();
      customOptionInputs.get(option.key)?.focus();
    }
  }

  function onCustomOptionInput(option: CustomOption, event: Event): void {
    option.text = (event.target as HTMLInputElement).value;
    emitCheckboxes(currentValues());
  }

  function onOptionChanged(event: Event): void {
    if (!(event.target instanceof HTMLInputElement)) {
      throw new TypeError('Expected a choice input event target.');
    }

    const input = event.target;

    if (!props.control.props.multiple) {
      customRadioSelected.value = false;
      emit('update:value', input.value);
      return;
    }

    const values = currentValues();
    const next = input.checked
      ? [...values, input.value]
      : values.filter((value) => value !== input.value);

    if (customCheckboxes.value) {
      emitCheckboxes(next);
    } else {
      emit('update:value', next);
    }
  }

  function onButtonClicked(value: ChoiceValue): void {
    const optionValue = inputValue(value);
    const values = Array.isArray(props.value)
      ? props.value.map(inputValue)
      : [];
    emit(
      'update:value',
      values.includes(optionValue)
        ? values.filter((value) => value !== optionValue)
        : [...values, optionValue]
    );
  }

  function optionId(index: number): string {
    return `${id}-${index}`;
  }

  /**
   * Whether “All” speaks for the options rather than merely toggling them: it
   * posts its own token and they post nothing.
   */
  function allIsSingleValue(): boolean {
    return (
      props.control.props.allLabel !== undefined &&
      props.control.props.allMode !== 'eachValue'
    );
  }

  function allValue(): string {
    return props.control.props.allValue ?? '*';
  }

  function groupAppearance(): 'button-group' | 'card-group' | undefined {
    if (props.control.props.presentation === 'buttons') {
      return 'button-group';
    }

    return props.control.props.options.some((option) => option.thumbnail)
      ? 'card-group'
      : undefined;
  }

  // A radio drawn as a button or card is one target, with no room for text
  // below its label or a toggletip inside it. Checkboxes are never drawn so.
  const described = computed(
    () => props.control.props.multiple || groupAppearance() === undefined
  );

  // Sorting, an “All” option, and the “Add item” menu render through
  // `craft-checkbox-select`; plain checkboxes stay a `craft-checkbox-group`.
  const useCheckboxSelect = computed(
    () =>
      props.control.props.presentation === 'add-menu' ||
      (props.control.props.presentation === 'checkboxes' &&
        (props.control.props.sortable === true ||
          props.control.props.allLabel !== undefined))
  );

  // Display order is owned by the client: the server sends the selected
  // options first, and the element reorders its items itself, so read the
  // order back from it rather than putting the old one back on the next render.
  const order = ref<string[]>(optionValues(props.control.props.options));

  watch(
    () => props.control.props.options,
    (options) => {
      const values = optionValues(options);
      order.value = [
        ...order.value.filter((value) => values.includes(value)),
        ...values.filter((value) => !order.value.includes(value)),
      ];
    }
  );

  /**
   * Puts the selected options first, in the value's order, as the server
   * does, so the next edit doesn't emit the order shown before.
   */
  function showSelectedInValueOrder(): void {
    const selectedValues = currentValues().filter((value) =>
      order.value.includes(value)
    );

    order.value = [
      ...selectedValues,
      ...order.value.filter((value) => !selectedValues.includes(value)),
    ];
  }

  function optionValues(options: ChoiceOption[]): string[] {
    return options.map((option) => inputValue(option.value));
  }

  const selectOptionsInOrder = computed<CheckboxSelectOption[]>(() => {
    const byValue = new Map(
      props.control.props.options.map((option) => [
        inputValue(option.value),
        option,
      ])
    );

    return order.value.flatMap((value) => {
      const option = byValue.get(value);

      return option
        ? [
            {
              label: option.label,
              ...(option.labelHtml !== undefined
                ? {labelHtml: option.labelHtml}
                : {}),
              ...(option.info !== undefined ? {info: option.info} : {}),
              ...(option.helpText !== undefined
                ? {helpText: option.helpText}
                : {}),
              value,
              disabled: !!option.disabled,
            },
          ]
        : [];
    });
  });

  const groupValue = computed<string[]>(() =>
    Array.isArray(props.value) ? props.value.map(inputValue) : []
  );

  function onCheckboxSelectChange(event: Event): void {
    // SAFETY: The listener is bound to the `craft-checkbox-select`.
    const element = event.currentTarget as CraftCheckboxSelect;
    order.value = element.options.map((option) => option.value);
    emit('update:value', element.value);
  }
</script>

<template>
  <craft-select
    v-if="control.props.presentation === 'select'"
    .labelSrOnly="fieldLabelSrOnly"
    :name="
      editable
        ? `${inputName(control.path)}${control.props.multiple ? '[]' : ''}`
        : ''
    "
    .disabled="!editable"
    :required="editable && required"
    :invalid="invalid"
  >
    <select
      slot="input"
      :name="
        editable
          ? `${inputName(control.path)}${control.props.multiple ? '[]' : ''}`
          : ''
      "
      :multiple="control.props.multiple"
      :disabled="!editable"
      :required="editable && required"
      :autocomplete="control.props.autocomplete"
      :aria-invalid="invalid ? 'true' : undefined"
      @change="onSelect"
    >
      <template v-for="group in selectGroups" :key="group.key">
        <optgroup v-if="group.label !== null" :label="group.label">
          <option
            v-for="option in group.options"
            :key="inputValue(option.value)"
            :value="inputValue(option.value)"
            :selected="selected(option.value)"
            :disabled="option.disabled"
          >
            {{ option.label }}
          </option>
        </optgroup>
        <template v-else>
          <option
            v-for="option in group.options"
            :key="inputValue(option.value)"
            :value="inputValue(option.value)"
            :selected="selected(option.value)"
            :disabled="option.disabled"
          >
            {{ option.label }}
          </option>
        </template>
      </template>
    </select>
  </craft-select>
  <craft-button-group
    v-else-if="
      control.props.presentation === 'buttons' && control.props.multiple
    "
    role="group"
    :aria-invalid="invalid ? 'true' : undefined"
  >
    <input
      v-if="editable"
      type="hidden"
      :name="inputName(control.path)"
      value=""
    />
    <input
      v-for="option in selectedOptions"
      :key="inputValue(option.value)"
      type="hidden"
      :name="`${inputName(control.path)}[]`"
      :value="inputValue(option.value)"
    />
    <!-- `icon` is bound as an attribute because `craft-button` doesn't reflect
         it, and its square icon-only treatment keys on the attribute. -->
    <craft-button
      v-for="option in control.props.options"
      :key="inputValue(option.value)"
      type="button"
      :value="inputValue(option.value)"
      .active="selected(option.value)"
      .disabled="!editable || option.disabled"
      :icon.attr="option.icon"
      :aria-label="
        iconOnly(option) || option.labelHtml ? option.label : undefined
      "
      @click="onButtonClicked(option.value)"
    >
      <!-- An icon-only option slots nothing: `craft-button` renders the icon
           itself, and only stays square while its light DOM is empty. -->
      <span
        v-if="!iconOnly(option) && option.labelHtml"
        v-html="option.labelHtml"
      />
      <template v-else-if="!iconOnly(option)">{{ option.label }}</template>
    </craft-button>
  </craft-button-group>
  <craft-checkbox-select
    v-else-if="useCheckboxSelect"
    role="group"
    :name="editable ? inputName(control.path) : undefined"
    .disabled="!editable"
    .sortable="control.props.sortable === true"
    :presentation="
      control.props.presentation === 'add-menu' ? 'add-menu' : 'checkboxes'
    "
    :all-label="control.props.allLabel ?? null"
    :all-value="allValue()"
    :all-mode="allIsSingleValue() ? 'single-value' : 'each-value'"
    :aria-invalid="invalid ? 'true' : undefined"
    .options="selectOptionsInOrder"
    .value="groupValue"
    @change="onCheckboxSelectChange"
  ></craft-checkbox-select>
  <component
    :is="control.props.multiple ? 'craft-checkbox-group' : 'craft-radio-group'"
    v-else
    :appearance="groupAppearance()"
    :name="
      editable
        ? control.props.multiple
          ? `${inputName(control.path)}[]`
          : radioName
        : ''
    "
    :required="editable && required"
    .disabled="!editable"
    .invalid="invalid"
  >
    <input
      v-if="control.props.multiple && editable"
      type="hidden"
      :name="inputName(control.path)"
      value=""
    />
    <div
      v-for="(option, index) in choiceOptions"
      :key="inputValue(option.value)"
    >
      <component
        :is="control.props.multiple ? 'craft-checkbox' : 'craft-radio'"
        :title="
          control.props.presentation === 'buttons' && iconOnly(option)
            ? option.label
            : undefined
        "
        .disabled="!editable || option.disabled"
        .value="inputValue(option.value)"
        .checked="selected(option.value)"
      >
        <span
          v-if="option.thumbnail?.svg && !control.props.multiple"
          slot="icon"
          :style="
            option.thumbnail.aspectRatio
              ? {aspectRatio: option.thumbnail.aspectRatio}
              : undefined
          "
          aria-hidden="true"
          v-html="option.thumbnail.svg"
        />
        <img
          v-else-if="option.thumbnail && !control.props.multiple"
          slot="icon"
          :src="option.thumbnail.src"
          :width="option.thumbnail.width"
          :height="option.thumbnail.height"
          :style="
            option.thumbnail.aspectRatio
              ? {aspectRatio: option.thumbnail.aspectRatio}
              : undefined
          "
          alt=""
        />
        <input
          slot="input"
          :id="optionId(index)"
          :type="control.props.multiple ? 'checkbox' : 'radio'"
          :name="
            editable
              ? control.props.multiple
                ? `${inputName(control.path)}[]`
                : radioName
              : ''
          "
          :value="inputValue(option.value)"
          :checked="selected(option.value)"
          :disabled="!editable || option.disabled"
          :required="editable && required && !control.props.multiple"
          :aria-invalid="invalid ? 'true' : undefined"
          @change="onOptionChanged"
        />
        <label slot="label" :for="optionId(index)">
          <craft-icon
            v-if="control.props.presentation === 'buttons' && iconOnly(option)"
            :name="option.icon"
            :label="option.label"
          />
          <!-- Inline, so an info icon can follow the label's last word. -->
          <span v-else-if="option.icon || option.color">
            <craft-icon
              v-if="option.icon"
              :name="option.icon"
              :style="option.color ? {color: option.color} : undefined"
            />
            <craft-indicator v-else :fill="option.color" />
            <span
              v-if="option.labelHtml"
              class="ms-sm"
              v-html="option.labelHtml"
            />
            <span v-else class="ms-sm">{{ option.label }}</span>
          </span>
          <span v-else-if="option.labelHtml" v-html="option.labelHtml" />
          <template v-else>{{ option.label }}</template>
        </label>
        <!-- Beside the label rather than in it, so it isn't part of the
          input's name. -->
        <craft-info-icon
          v-if="option.info && described"
          slot="label"
          data-info
          :label="t('More info about {name}', {name: option.label})"
          v-html="option.info"
        />
        <!-- Always rendered: the control describes its input by the help-text
          node it has when it connects, and creates one when there's none. -->
        <div
          slot="help-text"
          v-html="described ? (option.helpText ?? '') : ''"
        ></div>
      </component>
    </div>
    <template v-if="customCheckboxes">
      <div
        v-for="option in customOptions"
        :key="option.key"
        data-custom
        class="flex flex-wrap items-center gap-sm"
      >
        <craft-checkbox
          .disabled="!editable"
          .value="option.text"
          .checked="option.checked"
        >
          <input
            slot="input"
            :id="customOptionId(option)"
            type="checkbox"
            :name="editable ? `${inputName(control.path)}[]` : ''"
            :value="option.text"
            :checked="option.checked"
            :disabled="!editable"
            @change="onCustomOptionChecked(option, $event)"
          />
          <label slot="label" :for="customOptionId(option)">
            {{ t('Custom:') }}
          </label>
        </craft-checkbox>
        <div>
          <craft-input
            :label="t('Custom:')"
            label-sr-only
            .inputSize="'small'"
            .disabled="!editable || !option.checked"
          >
            <input
              :ref="
                (el) =>
                  el
                    ? customOptionInputs.set(option.key, el as HTMLInputElement)
                    : customOptionInputs.delete(option.key)
              "
              slot="input"
              type="text"
              :value="option.text"
              @input="onCustomOptionInput(option, $event)"
            />
          </craft-input>
        </div>
      </div>
      <craft-button
        v-if="editable"
        ref="addOptionButton"
        data-add-option
        type="button"
        icon="plus"
        variant="dashed"
        size="small"
        @click="addCustomOption"
      >
        {{ t('Add option') }}
      </craft-button>
    </template>
    <div
      v-if="customRadio"
      data-custom
      class="flex flex-wrap items-center gap-sm"
    >
      <craft-radio
        .disabled="!editable"
        .value="customRadioText"
        .checked="customRadioSelected"
      >
        <input
          slot="input"
          :id="customRadioId"
          type="radio"
          :name="editable ? radioName : ''"
          :value="customRadioText"
          :checked="customRadioSelected"
          :disabled="!editable"
          @change="onCustomRadioChecked"
        />
        <label slot="label" :for="customRadioId">{{ t('Custom:') }}</label>
      </craft-radio>
      <div>
        <craft-input
          :label="t('Custom:')"
          label-sr-only
          .inputSize="'small'"
          .disabled="!editable"
        >
          <input
            slot="input"
            type="text"
            :value="customRadioText"
            @input="onCustomRadioInput"
          />
        </craft-input>
      </div>
    </div>
  </component>
</template>
