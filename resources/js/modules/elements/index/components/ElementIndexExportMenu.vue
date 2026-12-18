<script setup lang="ts">
  import {ButtonVariant, t} from '@craftcms/ui';
  import {computed, shallowRef, useId} from 'vue';
  import type {ElementIndexExportFormat} from '@/modules/elements/index/types/exporters';

  interface Exporter {
    type: string;
    name: string;
    formattable: boolean;
  }

  const props = withDefaults(
    defineProps<{
      exporters: Exporter[];
      maxLimit?: number;
      disabled?: boolean;
      /** Whether to offer saving the index as an export plan. */
      canSavePlan?: boolean;
    }>(),
    {maxLimit: undefined, disabled: false, canSavePlan: false}
  );

  const emit = defineEmits<{
    export: [format: ElementIndexExportFormat, type: string, limit?: number];
    'save-plan': [];
  }>();

  const formats: ElementIndexExportFormat[] = [
    'csv',
    'xlsx',
    'json',
    'xml',
    'yaml',
  ];
  const limit = shallowRef<number | undefined>();
  const limitId = useId();
  /** Types the export pipeline handles, listed before the exporters. */
  const pipelineTypes = new Set(['visible', 'all']);
  const choices = computed(() =>
    props.exporters.flatMap((exporter) =>
      (exporter.formattable ? formats : formats.slice(0, 1)).map((format) => ({
        exporter,
        format,
      }))
    )
  );
</script>

<template>
  <craft-popover v-if="exporters.length">
    <craft-button
      slot="invoker"
      type="button"
      :variant="ButtonVariant.Fill"
      .disabled="disabled"
      >{{ t('Export') }}</craft-button
    >
    <div slot="content-body" class="flex flex-col gap-sm">
      <fieldset class="flex flex-col gap-sm">
        <legend class="sr-only">{{ t('Export Format') }}</legend>
        <label :for="limitId" class="flex items-center gap-md">
          {{ t('Limit') }}
          <input
            :id="limitId"
            v-model.number="limit"
            type="number"
            min="1"
            :max="maxLimit"
            :disabled="disabled"
            class="text small"
            @keydown.enter.stop.prevent
          />
        </label>
        <template
          v-for="(choice, index) in choices"
          :key="`${choice.exporter.type}:${choice.format}`"
        >
          <!-- Separates the column choices from the exporters below them. -->
          <hr
            v-if="
              index > 0 &&
              pipelineTypes.has(choices[index - 1]!.exporter.type) &&
              !pipelineTypes.has(choice.exporter.type)
            "
            class="m-0"
          />
          <craft-button
            type="button"
            :variant="ButtonVariant.Plain"
            .disabled="disabled"
            @click="emit('export', choice.format, choice.exporter.type, limit)"
            >{{ choice.exporter.name }}
            <template v-if="choice.exporter.formattable">
              ({{ choice.format.toUpperCase() }})
            </template></craft-button
          >
        </template>
      </fieldset>
      <template v-if="canSavePlan">
        <hr class="m-0" />
        <craft-button
          type="button"
          :variant="ButtonVariant.Plain"
          .disabled="disabled"
          @click="emit('save-plan')"
          >{{ t('Save as export plan') }}</craft-button
        >
      </template>
    </div>
  </craft-popover>
</template>
