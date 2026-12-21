<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import '@craftcms/ui/components/card/card';
  import {ref} from 'vue';
  import Stage from './Stage.vue';
  import TimelineItem from './TimelineItem.vue';

  type WorkflowReviewData = CraftCms.Cms.Workflow.Data.WorkflowReviewData;
  type WorkflowRun = WorkflowReviewData['runs'][number];

  const props = defineProps<{
    run: WorkflowRun;
    number: number;
    collapsible: boolean;
  }>();

  const expanded = ref(props.run.current);
</script>

<template>
  <!-- A lone run has no header: the panel already stands for it. -->
  <craft-card
    class="workflow-review-run"
    padding="md"
    :collapsible="collapsible"
    :collapsed="collapsible && !expanded"
    @craft-show.self="expanded = true"
    @craft-hide.self="expanded = false"
  >
    <template v-if="collapsible">
      <strong slot="label">{{ t('Review {number}', {number}) }}</strong>
      <span slot="badge" class="workflow-review-run__status">
        <craft-status
          :status="run.statusIndicator"
          :label="run.statusLabel"
        ></craft-status>
        {{ run.statusLabel }}
      </span>
    </template>

    <div class="workflow-review-run__content">
      <ol class="workflow-review-events workflow-review-submission">
        <li>
          <TimelineItem :event="run.submission" last />
        </li>
      </ol>

      <ol class="workflow-review-stages">
        <li
          v-for="(stage, stageIndex) in run.stages"
          :key="stageIndex"
          :aria-current="stage.current ? 'step' : undefined"
        >
          <Stage
            :run="run"
            :stage="stage"
            :number="stageIndex + 1"
            :collapsible="run.stages.length > 1"
          />
        </li>
      </ol>
    </div>
  </craft-card>
</template>

<style scoped>
  .workflow-review-run__status {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-xs);
    font-size: var(--c-text-sm);
  }

  .workflow-review-run__content,
  .workflow-review-stages,
  .workflow-review-events {
    display: grid;
    gap: var(--c-spacing-sm);
  }

  .workflow-review-run__content {
    gap: var(--c-spacing-md);
  }

  .workflow-review-stages,
  .workflow-review-events {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .workflow-review-stages {
    --_stage-radius: calc(var(--c-card-radius, var(--c-radius-md)) - 1px);
    gap: 0;
    margin-block-end: calc(-1 * var(--c-spacing-md));

    /* stylelint-disable-next-line craft/has-subject-only -- anchored on one list item */
    &
      > li:has(> :is(craft-disclosure, section)):not(
        :has(> craft-disclosure[open])
      )
      + li
      :deep(.workflow-review-stage > .workflow-review-stage__heading) {
      border-block-start: 1px solid var(--c-color-neutral-border-quiet);
    }

    &
      > li:last-child
      :deep(
        :is(
          craft-disclosure.workflow-review-stage:not([open])
            > .workflow-review-stage__heading,
          section.workflow-review-stage
            > .workflow-review-stage__heading:last-child
        )
      ) {
      --c-button-radius-end-start: var(--_stage-radius);
      --c-button-radius-end-end: var(--_stage-radius);
      border-end-start-radius: var(--_stage-radius);
      border-end-end-radius: var(--_stage-radius);
    }
  }
</style>
