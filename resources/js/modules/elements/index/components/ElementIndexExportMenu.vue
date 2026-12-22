<script setup lang="ts">
  import {ButtonVariant, t} from '@craftcms/ui';
  import {computed, nextTick, shallowRef, useId, useTemplateRef} from 'vue';
  import {isRtl} from '@/common/craft/direction';
  import type {
    ElementIndexExporter,
    ElementIndexExportFormat,
  } from '@/modules/elements/index/types/exporters';

  const props = withDefaults(
    defineProps<{
      exporters: ElementIndexExporter[];
      maxLimit?: number;
      disabled?: boolean;
      /** Whether to offer saving the index as an export plan. */
      canSavePlan?: boolean;
    }>(),
    {maxLimit: undefined, disabled: false, canSavePlan: false}
  );

  const emit = defineEmits<{
    export: [
      format: ElementIndexExportFormat,
      type: string,
      limit: number | undefined,
      includeSensitiveData: boolean,
    ];
    'save-plan': [];
  }>();

  const limit = shallowRef<number | undefined>();
  const limitId = useId();
  const sensitiveDataId = useId();
  /** Whether to include sensitive data, which exports otherwise remove. */
  const includeSensitiveData = shallowRef(false);
  const headingId = useId();
  const popover = useTemplateRef<HTMLElement & {hide(): Promise<void>}>(
    'popover'
  );
  const heading = useTemplateRef<HTMLElement>('heading');
  const typeLists = useTemplateRef<HTMLElement>('typeLists');

  /** The export type whose formats are showing, or null while the types are. */
  const chosen = shallowRef<ElementIndexExporter | null>(null);

  /** Types the export pipeline handles, listed before the exporters. */
  const pipelineTypes = new Set(['visible', 'all']);
  const columnTypes = computed(() =>
    props.exporters.filter((exporter) => pipelineTypes.has(exporter.type))
  );
  const otherTypes = computed(() =>
    props.exporters.filter((exporter) => !pipelineTypes.has(exporter.type))
  );

  const forwardIcon = isRtl() ? 'chevron-left' : 'chevron-right';
  const backIcon = isRtl() ? 'arrow-right' : 'arrow-left';

  /**
   * Shows a type's formats, with focus on their heading, which names the type.
   * An exporter that writes its own file has no formats, so it exports
   * straight away, unless the user can choose to include sensitive data.
   */
  async function choose(exporter: ElementIndexExporter): Promise<void> {
    if (!exporter.formats?.length && !exporter.canIncludeSensitiveData) {
      exportAs(exporter, 'csv');

      return;
    }

    chosen.value = exporter;
    await nextTick();
    heading.value?.focus();
  }

  /** Returns to the types, with focus on the one that was chosen. */
  async function back(): Promise<void> {
    const type = chosen.value?.type;
    chosen.value = null;
    await nextTick();
    [...(typeLists.value?.querySelectorAll<HTMLElement>('[data-type]') ?? [])]
      .find((button) => button.dataset.type === type)
      ?.focus();
  }

  function exportAs(
    exporter: ElementIndexExporter,
    format: ElementIndexExportFormat
  ): void {
    emit(
      'export',
      format,
      exporter.type,
      limit.value,
      Boolean(exporter.canIncludeSensitiveData && includeSensitiveData.value)
    );
    void popover.value?.hide();
  }

  /**
   * Escape on the formats steps back to the types, as it does out of a
   * command palette view. Canceling it keeps the popover open.
   */
  function onKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || !chosen.value || event.defaultPrevented) {
      return;
    }

    event.preventDefault();
    void back();
  }
</script>

<template>
  <craft-popover
    v-if="exporters.length"
    ref="popover"
    @craft-hide.self="
      chosen = null;
      includeSensitiveData = false;
    "
  >
    <craft-button
      slot="invoker"
      type="button"
      :variant="ButtonVariant.Fill"
      .disabled="disabled"
      >{{ t('Export') }}</craft-button
    >
    <div
      slot="content-body"
      class="export-menu flex flex-col gap-sm"
      @keydown="onKeydown"
    >
      <template v-if="chosen">
        <craft-button
          type="button"
          size="small"
          :icon="backIcon"
          class="self-start"
          :variant="ButtonVariant.Plain"
          @click="back"
          >{{ t('Back') }}</craft-button
        >
        <h2
          :id="headingId"
          ref="heading"
          tabindex="-1"
          class="export-menu__heading"
        >
          {{ chosen.name }}
        </h2>
        <label
          v-if="chosen.canIncludeSensitiveData"
          :for="sensitiveDataId"
          class="export-menu__option"
        >
          <input
            :id="sensitiveDataId"
            v-model="includeSensitiveData"
            type="checkbox"
            :disabled="disabled"
            @keydown.enter.stop.prevent
          />
          {{ t('Include sensitive data') }}
        </label>
        <ul
          v-if="chosen.formats?.length"
          :aria-labelledby="headingId"
          class="export-menu__list"
        >
          <li
            v-for="format in chosen.formats"
            :key="format.extension"
            class="flex items-center"
          >
            <craft-button
              type="button"
              align="start"
              :class="{'w-full': !format.disabledReason}"
              :variant="ButtonVariant.Plain"
              .disabled="disabled || Boolean(format.disabledReason)"
              :focusable-when-disabled="format.disabledReason ? '' : undefined"
              :aria-describedby="
                format.disabledReason
                  ? `${headingId}-${format.extension}-reason`
                  : undefined
              "
              @click="exportAs(chosen, format.extension)"
              >{{ format.name }}</craft-button
            >
            <craft-info-icon
              v-if="format.disabledReason"
              :label="t('More info about {name}', {name: format.name})"
            >
              <span :id="`${headingId}-${format.extension}-reason`">
                {{ format.disabledReason }}
              </span>
            </craft-info-icon>
          </li>
        </ul>
        <craft-button
          v-else
          type="button"
          class="self-start"
          :variant="ButtonVariant.Fill"
          .disabled="disabled"
          @click="exportAs(chosen, 'csv')"
          >{{ t('Export') }}</craft-button
        >
      </template>
      <template v-else>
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
        <div ref="typeLists" class="flex flex-col gap-sm">
          <template
            v-for="(types, index) in [columnTypes, otherTypes].filter(
              (list) => list.length
            )"
            :key="index"
          >
            <hr v-if="index > 0" class="m-0" />
            <ul class="export-menu__list">
              <li v-for="exporter in types" :key="exporter.type">
                <craft-button
                  type="button"
                  align="start"
                  class="export-menu__type w-full"
                  :data-type="exporter.type"
                  :variant="ButtonVariant.Plain"
                  .disabled="disabled"
                  @click="choose(exporter)"
                  >{{ exporter.name }}
                  <craft-icon
                    v-if="
                      exporter.formats?.length ||
                      exporter.canIncludeSensitiveData
                    "
                    slot="suffix"
                    :name="forwardIcon"
                  ></craft-icon
                ></craft-button>
              </li>
            </ul>
          </template>
        </div>
        <template v-if="canSavePlan">
          <hr class="m-0" />
          <craft-button
            type="button"
            align="start"
            class="w-full"
            :variant="ButtonVariant.Plain"
            .disabled="disabled"
            @click="emit('save-plan')"
            >{{ t('Save as export plan') }}</craft-button
          >
        </template>
      </template>
    </div>
  </craft-popover>
</template>

<style scoped>
  .export-menu {
    min-inline-size: 14rem;
  }

  .export-menu__heading {
    margin: 0;
    padding-inline: var(--c-form-control-spacing-inline);
    font-size: var(--c-text-md);
    font-weight: var(--font-weight-semibold);
    overflow-wrap: anywhere;
  }

  .export-menu__option {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm, 0.5rem);
    padding-inline: var(--c-form-control-spacing-inline);
  }

  .export-menu__list {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .export-menu__type::part(label) {
    flex-grow: 1;
  }
</style>
