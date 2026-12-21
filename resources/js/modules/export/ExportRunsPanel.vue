<script setup lang="ts">
  /**
   * An export plan's latest runs in its details sidebar, newest first, with a
   * link to them all when there are more. Its rail icon is marked while the
   * latest run has failed, so that's noticed with the panel closed.
   */
  import {t} from '@craftcms/ui';
  import {computed} from 'vue';
  import CpLink from '@/common/components/CpLink.vue';
  import ScreenPanel from '@/common/components/ScreenPanel.vue';
  import ExportRunFile from './ExportRunFile.vue';
  import ExportRunStatus from './ExportRunStatus.vue';
  import type {ExportRun} from './runs';

  const {runs, count, url} = defineProps<{
    /** The latest runs, newest first. */
    runs: ExportRun[];
    /** How many runs the plan has kept. */
    count: number;
    /** Where they're all listed. */
    url: string;
  }>();

  const alert = computed(() =>
    runs[0]?.status === 'failed' ? t('The latest run failed.') : null
  );

  /** How many rows it exported, and how big its file is, once it's finished. */
  function summary(run: ExportRun): string {
    return [
      t('{count, plural, =1{# row} other{# rows}}', {count: run.exported}),
      run.sizeLabel,
    ]
      .filter(Boolean)
      .join(' · ');
  }
</script>

<template>
  <ScreenPanel
    id="runs"
    :label="t('Activity')"
    icon="wave-pulse"
    :order="1"
    :alert="alert"
    :closed-by-default="!runs.length"
  >
    <template v-if="count > runs.length" #header-actions>
      <CpLink :href="url" class="text-sm me-md">
        {{ t('View all activity') }}
        <craft-icon name="circle-arrow-right" />
      </CpLink>
    </template>
    <div v-if="!runs.length" class="export-runs-panel__section text-quiet">
      {{ t('This export plan hasn’t been run yet.') }}
    </div>
    <div v-else class="export-runs-panel__section">
      <ul class="export-runs-panel__runs">
        <li v-for="run in runs" :key="run.id" class="export-runs-panel__run">
          <div class="export-runs-panel__started">
            <span :title="run.started.title">{{ run.started.label }}</span>
            <span v-if="run.user" class="text-quiet">{{
              t('by {user}', {user: run.user})
            }}</span>
          </div>
          <ExportRunStatus :run="run" />
          <small v-if="run.status === 'successful'" class="text-quiet">{{
            summary(run)
          }}</small>
          <ExportRunFile v-if="run.status === 'successful'" :run="run" />
        </li>
      </ul>
    </div>
  </ScreenPanel>
</template>

<style scoped>
  .export-runs-panel__section {
    padding-block: var(--c-spacing-lg);
    padding-inline: var(--cp-container-padding);
  }

  .export-runs-panel__runs {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .export-runs-panel__run {
    display: grid;
    gap: var(--c-spacing-xs);
    padding-block: var(--c-spacing-lg);
    font-size: var(--c-text-sm);
  }

  .export-runs-panel__run + .export-runs-panel__run {
    border-block-start: 1px solid var(--c-color-border-quiet);
  }

  .export-runs-panel__started {
    display: flex;
    flex-wrap: wrap;
    gap: var(--c-spacing-sm);
    font-weight: bold;
  }
</style>
