<script setup lang="ts">
  import '@craftcms/ui/components/badge/badge';
  import '@craftcms/ui/components/button/button';
  import {t} from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import CpLink from '@/common/components/CpLink.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import type {ActionItems} from '@/common/types';
  import {
    create,
    destroy,
    duplicate,
    run,
  } from '@actions/Export/ExportPlansController';
  import ExportRunFile from '@/modules/export/ExportRunFile.vue';
  import ExportRunStatus from '@/modules/export/ExportRunStatus.vue';
  import {useRunUpdates, type ExportRun} from '@/modules/export/runs';

  interface ExportPlan {
    uid: string | null;
    name: string;
    handle: string;
    description: string | null;
    editable: boolean;
    source: string | null;
    format: string;
    url: string;
    latestRun: ExportRun | null;
    /** Where the plan's runs are listed. */
    activityUrl: string;
  }

  const props = defineProps<{
    canSave: boolean;
    canDelete: boolean;
    canTrigger: boolean;
    /** Where every plan's runs are listed. */
    activityUrl: string;
    plans: ExportPlan[];
  }>();

  useRunUpdates(
    () =>
      props.plans.flatMap((plan) => (plan.latestRun ? [plan.latestRun] : [])),
    ['plans']
  );

  /** Posts a run of a saved plan by its uid, and of one registered in code by its handle. */
  function startRun(plan: ExportPlan): void {
    router.post(
      run().url,
      plan.editable ? {uid: plan.uid} : {handle: plan.handle},
      {preserveScroll: true}
    );
  }

  function planActions(plan: ExportPlan): ActionItems {
    const actions: ActionItems = [
      {
        type: 'link',
        label: plan.editable ? t('Edit') : t('View'),
        href: plan.url,
      },
    ];

    if (props.canSave && plan.editable) {
      actions.push({
        type: 'button',
        label: t('Duplicate'),
        onClick: () =>
          router.post(duplicate().url, {uid: plan.uid}, {preserveScroll: true}),
      });
    }

    if (props.canDelete && plan.editable) {
      actions.push({
        type: 'button',
        label: t('Delete'),
        variant: 'danger',
        onClick: () => {
          if (
            window.confirm(
              t('Are you sure you want to delete “{name}”?', {name: plan.name})
            )
          ) {
            router.delete(destroy().url, {
              data: {uid: plan.uid},
              preserveScroll: true,
            });
          }
        },
      });
    }

    return actions;
  }

  function headingId(plan: ExportPlan): string {
    return `export-plan-${plan.handle}`;
  }
</script>

<template>
  <LayoutSlot name="content-actions">
    <CpButtonLink icon="wave-pulse" :href="activityUrl">
      {{ t('Activity') }}
    </CpButtonLink>
    <CpButtonLink v-if="canSave" variant="primary" icon="plus" :href="create()">
      {{ t('New export plan') }}
    </CpButtonLink>
  </LayoutSlot>

  <CpContainer>
    <template #full>
      <ul
        v-if="plans.length"
        class="export-plans"
        :aria-label="t('Export plans')"
      >
        <li v-for="plan in plans" :key="plan.handle" class="export-plan">
          <article :aria-labelledby="headingId(plan)">
            <div class="export-plan__header">
              <div class="export-plan__title">
                <h2 :id="headingId(plan)" class="export-plan__name">
                  <CpLink :href="plan.url">{{ plan.name }}</CpLink>
                  <craft-badge v-if="!plan.editable" size="small" no-prefix>{{
                    t('Code')
                  }}</craft-badge>
                </h2>
                <p v-if="plan.description" class="text-quiet">
                  {{ plan.description }}
                </p>
                <p class="export-plan__meta text-quiet">
                  <span v-if="plan.source">{{ plan.source }}</span>
                  <span>{{ plan.format }}</span>
                  <craft-copy-attribute :value="plan.handle">{{
                    plan.handle
                  }}</craft-copy-attribute>
                </p>
              </div>
              <craft-button
                v-if="canTrigger"
                size="small"
                icon="play"
                :aria-label="t('Run {name}', {name: plan.name})"
                @click="startRun(plan)"
                >{{ t('Run') }}</craft-button
              >
              <ActionMenu
                v-if="planActions(plan).length"
                :label="t('Actions for {item}', {item: plan.name})"
                :actions="planActions(plan)"
              />
            </div>

            <div class="export-plan__latest-run">
              <template v-if="plan.latestRun">
                <span class="text-quiet">{{ t('Latest run:') }}</span>
                <span :title="plan.latestRun.started.title">{{
                  plan.latestRun.started.label
                }}</span>
                <ExportRunStatus :run="plan.latestRun" />
                <ExportRunFile
                  v-if="plan.latestRun.status === 'successful'"
                  :run="plan.latestRun"
                />
              </template>
              <span v-else class="text-quiet">{{ t('Not run yet.') }}</span>
              <CpLink
                v-if="plan.latestRun"
                :href="plan.activityUrl"
                :aria-label="t('View activity for {name}', {name: plan.name})"
                >{{ t('View activity') }}</CpLink
              >
            </div>
          </article>
        </li>
      </ul>
      <craft-empty
        v-else
        appearance="fill"
        :label="t('No export plans yet.')"
        icon="light/arrow-up-from-bracket"
      />
    </template>
  </CpContainer>
</template>

<style scoped>
  .export-plans {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .export-plan {
    padding-inline: var(--cp-container-padding, var(--c-spacing-md));
    padding-block: var(--c-spacing-lg);
  }

  .export-plan + .export-plan {
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  .export-plan__header {
    display: flex;
    align-items: start;
    gap: var(--c-spacing-md);
  }

  .export-plan__title {
    flex: 1;
    min-inline-size: 0;
  }

  .export-plan__name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-sm);
    margin: 0;
    font-size: var(--c-text-md);
  }

  .export-plan__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-md);
  }

  .export-plan__latest-run {
    display: flex;
    flex-wrap: wrap;
    align-items: start;
    gap: var(--c-spacing-xs) var(--c-spacing-md);
    margin-block-start: var(--c-spacing-sm);
    font-size: var(--c-text-sm);
  }
</style>
