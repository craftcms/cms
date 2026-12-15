<script setup lang="ts">
  import '@craftcms/ui/components/field/field';
  import '@craftcms/ui/components/info-icon/info-icon';
  import {t} from '@craftcms/ui/utilities/translate';
  import {computed, getCurrentInstance, provide} from 'vue';
  import {FieldLabelSrOnly, uiChangeFromEvent, pathsMatch} from '../runtime';
  import {stripEmphasis} from '@/common/utils/emphasis';
  import {useOptionalUiRenderer} from '../renderer/context';
  import type {
    UiChange,
    UiChangeKind,
    UiNodePayload,
    UiPayload,
    UiValue,
  } from '../types';

  const props = defineProps<{
    node: UiNodePayload;
    value: UiValue;
    /** The column heading, which the stacked layout shows above the control. */
    heading: string;
    /** The heading and the row, which name the control. */
    label: string;
    /** The label for a column without a heading, in the stacked layout. */
    narrowLabel?: string;
    infoHtml?: string;
    editable: boolean;
    invalid?: boolean;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    uiScope: string[];
    uiRefreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'update:value', value: UiValue, kind?: UiChangeKind): void;
    (event: 'change', change: UiChange): void;
  }>();
  const components = getCurrentInstance()!.appContext.components;
  const failure = useOptionalUiRenderer()?.fail;
  provide(
    FieldLabelSrOnly,
    computed(() => true)
  );
  const control = computed(() => {
    const control = props.node.control!;
    return !props.editable && control.mode === 'editable'
      ? {...control, mode: 'disabled' as const}
      : control;
  });
  const component = computed(() => {
    const component = components[control.value.component];
    if (!component)
      failure?.(`UI Control [${control.value.component}] is not registered.`);
    return component;
  });
  const messages = computed(() =>
    props.errors.flatMap((error) =>
      pathsMatch(error.path, control.value.path) ? error.messages : []
    )
  );

  function onChange(change: UiChange | Event): void {
    const uiChange = uiChangeFromEvent(change);
    if (uiChange) emit('change', uiChange);
  }
</script>

<template>
  <craft-field
    .required="Boolean(node.props.required)"
    .hasErrors="invalid || messages.length > 0"
    :data-ui-control-path="JSON.stringify(control.path)"
    :data-ui-touched="touchedPaths.has(JSON.stringify(control.path))"
  >
    <!-- The stacked layout shows the heading, while the full label names the control -->
    <label v-if="heading" slot="label">
      <span aria-hidden="true">{{ heading }}</span>
      <span class="sr-only">{{ label }}</span>
    </label>
    <!-- A column without a heading shows “Value” in the stacked layout only -->
    <label v-else slot="label">
      <span class="cp-table-cell-label--wide sr-only">{{ label }}</span>
      <span class="cp-table-cell-label--narrow" aria-hidden="true">{{
        t('Value')
      }}</span>
      <span class="cp-table-cell-label--narrow sr-only">{{
        narrowLabel ?? label
      }}</span>
    </label>
    <craft-info-icon
      v-if="infoHtml"
      slot="label-extra"
      class="cp-table-cell-info"
      :label="t('More info about {name}', {name: narrowLabel ?? label})"
      .disabled="!editable"
    >
      <span v-html="infoHtml" />
    </craft-info-icon>
    <component
      :is="component"
      slot="input"
      v-if="component"
      :control="control"
      :value="value"
      :label="label"
      :editable="editable && control.mode === 'editable'"
      :invalid="invalid || messages.length > 0"
      :required="Boolean(node.props.required)"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :ui-scope="uiScope"
      :ui-refreshable="uiRefreshable"
      :aria-invalid="invalid || messages.length ? 'true' : undefined"
      @update:value="
        (value: UiValue, kind?: UiChangeKind) =>
          emit('update:value', value, kind)
      "
      @change="onChange"
    />
    <ul v-if="messages.length" slot="feedback" class="error-list">
      <li v-for="message in messages" :key="message">
        {{ stripEmphasis(message) }}
      </li>
    </ul>
  </craft-field>
</template>
