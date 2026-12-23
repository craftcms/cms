<script setup lang="ts">
  /**
   * An export run's file: a link to download it while it's kept, with when
   * it's deleted, or its name once it's gone, if the run didn't finish, or
   * with why it can't be downloaded.
   */
  import {t} from '@craftcms/ui';
  import {useId} from 'vue';
  import type {ExportRun} from './runs';

  const {run} = defineProps<{run: ExportRun}>();

  const downloadId = useId();
  const fileId = useId();
  const startedId = useId();
</script>

<template>
  <span class="export-run-file">
    <template v-if="run.downloadUrl">
      <a
        :id="downloadId"
        :href="run.downloadUrl"
        :aria-labelledby="`${downloadId} ${fileId} ${startedId}`"
        download
        >{{ t('Download') }}</a
      >
      <span :id="startedId" hidden>{{ run.started.label }}</span>
      <span class="text-quiet">
        <span :id="fileId">{{ run.filename }}</span>
        <template v-if="run.expires">
          ·
          {{ t('Kept until {date}', {date: run.expires.label}) }}
        </template>
      </span>
    </template>
    <span v-else class="text-quiet"
      >{{ run.filename
      }}<template v-if="run.downloadNote">
        · {{ run.downloadNote }}</template
      ></span
    >
  </span>
</template>

<style scoped>
  .export-run-file {
    display: inline-flex;
    flex-wrap: wrap;
    column-gap: var(--c-spacing-sm);
    white-space: normal;
  }
</style>
