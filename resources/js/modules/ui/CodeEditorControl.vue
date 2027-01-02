<script setup lang="ts">
  import {useId} from 'vue';
  import '../code-editor/code-editor';
  import type {UiControlPayload} from './types';
  import {inputName} from './runtime';

  type CodeEditorControlProps = {
    language?: 'json' | 'javascript' | 'css';
    schema?: Record<string, unknown>;
    rows?: number;
  };

  defineProps<{
    control: UiControlPayload<CodeEditorControlProps>;
    value: string | null;
    editable: boolean;
    invalid: boolean;
    required: boolean;
  }>();
  const inputId = useId();
  const emit = defineEmits<{
    (event: 'update:value', value: string, kind: 'typing'): void;
  }>();
</script>

<template>
  <craft-code-editor
    v-bind="$attrs"
    :language="control.props.language"
    .schema="control.props.schema ?? null"
    :readonly="control.mode !== 'editable' ? '' : undefined"
    .value="value ?? ''"
  >
    <textarea
      :id="inputId"
      :name="editable ? inputName(control.path) : ''"
      :value="value ?? ''"
      :rows="control.props.rows ?? 12"
      :required="editable && required"
      :readonly="control.mode === 'readOnly'"
      :disabled="control.mode === 'disabled'"
      :aria-invalid="invalid ? 'true' : undefined"
      @input="
        emit(
          'update:value',
          ($event.target as HTMLTextAreaElement).value,
          'typing'
        )
      "
    ></textarea>
  </craft-code-editor>
</template>
