<script setup lang="ts">
  /**
   * How an export run went: its status, with the error that failed it and
   * the warnings about what it couldn't export as asked.
   */
  import '@craftcms/ui/components/icon/icon';
  import '@craftcms/ui/components/spinner/spinner';
  import {t} from '@craftcms/ui';
  import {computed, useId} from 'vue';
  import {statusLabel, type ExportRun} from './runs';

  const {run} = defineProps<{run: ExportRun}>();

  const warningsId = useId();
  const icon = computed(() => {
    switch (run.status) {
      case 'pending':
        return 'clock';
      case 'successful':
        return 'circle-check';
      case 'failed':
        return 'triangle-exclamation';
    }

    return null;
  });
</script>

<template>
  <span class="export-run-status">
    <span
      class="export-run-status__label"
      :class="`export-run-status__label--${run.status}`"
    >
      <craft-spinner v-if="run.status === 'running'" size="small" />
      <craft-icon v-else-if="icon" :name="icon" aria-hidden="true" />
      {{ statusLabel(run) }}
    </span>
    <span v-if="run.error" class="export-run-status__error">{{
      run.error
    }}</span>
    <template v-if="run.warnings.length">
      <span :id="warningsId" class="export-run-status__error">{{
        t('Warnings:')
      }}</span>
      <ul class="export-run-status__warnings" :aria-labelledby="warningsId">
        <li v-for="warning in run.warnings" :key="warning">{{ warning }}</li>
      </ul>
    </template>
  </span>
</template>

<style scoped>
  .export-run-status {
    display: inline-grid;
    gap: var(--c-spacing-xs);
  }

  .export-run-status__label {
    display: inline-flex;
    align-items: center;
    gap: var(--c-spacing-sm);
  }

  .export-run-status__label--successful craft-icon {
    color: var(--c-color-success-on-quiet);
  }

  .export-run-status__label--failed {
    color: var(--c-color-danger-on-quiet);
    font-weight: var(--font-weight-semibold);
  }

  .export-run-status__warnings {
    margin: 0;
    padding-inline-start: var(--c-spacing-lg);
    list-style: disc;
  }
</style>
