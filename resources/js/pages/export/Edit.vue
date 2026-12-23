<script setup lang="ts">
  /**
   * An export plan's edit screen, with a button beside Save that runs the plan
   * as it's saved. The form's changes would be left out of the run, so the
   * button waits until they're saved.
   */
  import type {UrlMethodPair} from '@inertiajs/core';
  import {t} from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import {computed, shallowRef, useTemplateRef} from 'vue';
  import {run} from '@actions/Export/ExportPlansController';
  import type {ActionItemButton, FormAction} from '@/common/types';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import UiPage from '@/pages/Ui.vue';
  import ExportRunsPanel from '@/modules/export/ExportRunsPanel.vue';
  import {useRunUpdates, type ExportRun} from '@/modules/export/runs';
  import type {UiPayload} from '@/modules/ui/types';

  const props = defineProps<{
    ui: UiPayload;
    /** Missing when the plan is only shown. */
    submit?: UrlMethodPair | null;
    refreshUrl?: string | null;
    formActions?: FormAction[];
    submitButtonLabel?: string;
    /** The plan's latest runs, how many it has kept, and where they're listed. Missing until it's saved. */
    runs?: {latest: ExportRun[]; count: number; url: string} | null;
    /** What running the plan posts. Missing until it's saved, or when the user can't run plans. */
    runTarget?: {uid: string} | {handle: string} | null;
  }>();

  useRunUpdates(() => props.runs?.latest ?? [], ['runs']);

  const uiPage = useTemplateRef('uiPage');
  /** Whether the form has changes a run wouldn't include. */
  const unsaved = computed(() => uiPage.value?.form.isDirty ?? false);
  /** Whether a run has been asked for that hasn't been answered yet. */
  const starting = shallowRef(false);

  function startRun(): void {
    if (!props.runTarget) {
      return;
    }

    router.post(run().url, props.runTarget, {
      preserveScroll: true,
      onStart: () => (starting.value = true),
      onFinish: () => (starting.value = false),
    });
  }

  /** Beside Save, for those who can edit the plan. A read-only page has no save form, so its button goes in the footer's own slot. */
  const additionalButtons = computed<ActionItemButton[]>(() =>
    props.runTarget && props.submit
      ? [
          {
            label: t('Run plan'),
            disabled: starting.value || unsaved.value,
            disabledReason: unsaved.value
              ? t('Save the plan before running it.')
              : null,
            onClick: startRun,
          },
        ]
      : []
  );
</script>

<template>
  <LayoutSlot v-if="runTarget && !submit" name="additional-buttons">
    <craft-button
      type="button"
      icon="play"
      .disabled="starting"
      @click="startRun"
      >{{ t('Run plan') }}</craft-button
    >
  </LayoutSlot>
  <ExportRunsPanel
    v-if="runs"
    :runs="runs.latest"
    :count="runs.count"
    :url="runs.url"
  />
  <UiPage
    ref="uiPage"
    :ui="ui"
    :submit="submit ?? undefined"
    :refresh-url="refreshUrl ?? undefined"
    :form-actions="formActions"
    :submit-button-label="submitButtonLabel"
    :form-additional-buttons="additionalButtons"
  />
</template>
