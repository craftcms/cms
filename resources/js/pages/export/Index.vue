<script setup lang="ts">
  import '@craftcms/ui/components/badge/badge';
  import '@craftcms/ui/components/button/button';
  import {t} from '@craftcms/ui';
  import {computed, watch} from 'vue';
  import {router, usePoll} from '@inertiajs/vue3';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import CpLink from '@/common/components/CpLink.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import type {ActionItems} from '@/common/types';
  import {
    create,
    destroy,
    duplicate,
    run,
  } from '@actions/Export/ExportPlansController';

  interface ExportRun {
    id: string;
    status: 'pending' | 'running' | 'successful' | 'failed';
    progress: number;
    format: string;
    filename: string;
    sizeLabel: string | null;
    error: string | null;
    warnings: string[];
    user: string | null;
    started: {label: string; title: string};
    expires: {label: string; title: string} | null;
    downloadUrl: string | null;
  }

  interface ExportPlan {
    uid: string | null;
    name: string;
    handle: string;
    description: string | null;
    editable: boolean;
    source: string | null;
    format: string;
    url: string;
    runs: ExportRun[];
  }

  const props = defineProps<{
    canSave: boolean;
    canDelete: boolean;
    canTrigger: boolean;
    plans: ExportPlan[];
  }>();

  const {announce} = useAnnouncer();

  function unfinished(exportRun: ExportRun): boolean {
    return exportRun.status === 'pending' || exportRun.status === 'running';
  }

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

  const poll = usePoll(2000, {only: ['plans']}, {autoStart: false});
  const runs = computed(() => props.plans.flatMap((plan) => plan.runs));

  watch(
    () => runs.value.some(unfinished),
    (running) => (running ? poll.start() : poll.stop()),
    {immediate: true}
  );

  // a run that finishes while the plans are shown says so, and brings its notification in
  watch(runs, (current, previous) => {
    const finished = current.filter(
      (exportRun) =>
        !unfinished(exportRun) &&
        previous.some(
          (before) => before.id === exportRun.id && unfinished(before)
        )
    );

    if (!finished.length) {
      return;
    }

    const plan = props.plans.find((plan) =>
      plan.runs.some((exportRun) => exportRun.id === finished[0]!.id)
    );
    announce(
      finished[0]!.status === 'successful'
        ? t('The “{name}” export is ready to download.', {name: plan?.name})
        : t('The “{name}” export failed.', {name: plan?.name})
    );
    router.reload({only: ['craft']});
  });

  function statusLabel(exportRun: ExportRun): string {
    switch (exportRun.status) {
      case 'pending':
        return t('Waiting to run');
      case 'running':
        return t('Running: {percent, number}% done', {
          percent: exportRun.progress,
        });
      case 'successful':
        return t('Successful');
      default:
        return t('Failed');
    }
  }

  function headingId(plan: ExportPlan): string {
    return `export-plan-${plan.handle}`;
  }

  function runId(exportRun: ExportRun, part: string): string {
    return `export-run-${exportRun.id}-${part}`;
  }
</script>

<template>
  <LayoutSlot v-if="canSave" name="content-actions">
    <CpButtonLink variant="primary" icon="plus" :href="create()">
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

            <table v-if="plan.runs.length" class="export-plan__runs">
              <caption class="sr-only">
                {{ t('Recent runs of {name}', {name: plan.name}) }}
              </caption>
              <thead>
                <tr>
                  <th scope="col">{{ t('Started') }}</th>
                  <th scope="col">{{ t('Status') }}</th>
                  <th scope="col">{{ t('Size') }}</th>
                  <th scope="col">{{ t('File') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="exportRun in plan.runs" :key="exportRun.id">
                  <th scope="row">
                    <span :id="runId(exportRun, 'started')">{{
                      exportRun.started.label
                    }}</span>
                    <template v-if="exportRun.user">
                      {{ ' ' }}
                      <span class="text-quiet">{{
                        t('by {user}', {user: exportRun.user})
                      }}</span>
                    </template>
                  </th>
                  <td>
                    <span
                      :class="{
                        'export-plan__failed': exportRun.status === 'failed',
                      }"
                      >{{ statusLabel(exportRun) }}</span
                    >
                    <span v-if="exportRun.error" class="export-plan__error">{{
                      exportRun.error
                    }}</span>
                    <template v-if="exportRun.warnings.length">
                      <span
                        :id="runId(exportRun, 'warnings')"
                        class="export-plan__error"
                        >{{ t('Warnings:') }}</span
                      >
                      <ul
                        class="export-plan__warnings"
                        :aria-labelledby="runId(exportRun, 'warnings')"
                      >
                        <li
                          v-for="warning in exportRun.warnings"
                          :key="warning"
                        >
                          {{ warning }}
                        </li>
                      </ul>
                    </template>
                  </td>
                  <td>{{ exportRun.sizeLabel ?? '–' }}</td>
                  <td>
                    <template v-if="exportRun.downloadUrl">
                      <a
                        :id="runId(exportRun, 'download')"
                        :href="exportRun.downloadUrl"
                        :aria-labelledby="`${runId(exportRun, 'download')} ${runId(exportRun, 'file')} ${runId(exportRun, 'started')}`"
                        download
                        >{{ t('Download') }}</a
                      >
                      <span class="text-quiet">
                        <span :id="runId(exportRun, 'file')">{{
                          exportRun.filename
                        }}</span>
                        <template v-if="exportRun.expires">
                          ·
                          {{
                            t('Kept until {date}', {
                              date: exportRun.expires.label,
                            })
                          }}
                        </template>
                      </span>
                    </template>
                    <span v-else class="text-quiet">{{
                      exportRun.filename
                    }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
            <p v-else class="export-plan__no-runs text-quiet">
              {{ t('Not run yet.') }}
            </p>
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

  .export-plan__runs {
    inline-size: 100%;
    margin-block-start: var(--c-spacing-md);
    border-collapse: collapse;
    font-size: var(--c-text-sm);
  }

  .export-plan__runs th,
  .export-plan__runs td {
    padding-block: var(--c-spacing-xs);
    padding-inline-end: var(--c-spacing-md);
    text-align: start;
    vertical-align: top;
  }

  .export-plan__runs thead th {
    color: var(--c-color-neutral-on-normal);
    font-weight: var(--font-weight-medium);
  }

  .export-plan__runs tbody th {
    font-weight: normal;
  }

  .export-plan__runs tbody tr {
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  .export-plan__runs td:last-child > * + * {
    margin-inline-start: var(--c-spacing-sm);
  }

  .export-plan__failed {
    color: var(--c-color-danger-on-quiet);
    font-weight: var(--font-weight-semibold);
  }

  .export-plan__error {
    display: block;
  }

  .export-plan__warnings {
    margin: 0;
    padding-inline-start: var(--c-spacing-lg);
    list-style: disc;
  }

  .export-plan__no-runs {
    margin-block-start: var(--c-spacing-sm);
  }
</style>
