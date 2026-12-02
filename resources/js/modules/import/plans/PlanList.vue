<script setup lang="ts">
  /** Import plans as a list, each its own article, named by its heading. */
  import '@craftcms/ui/components/badge/badge';
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/checkbox/checkbox';
  import '@craftcms/ui/components/tooltip/tooltip';
  import {t} from '@craftcms/ui';
  import {computed, ref, watch} from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import CpLink from '@/common/components/CpLink.vue';
  import {openSlideout} from '@/common/slideouts';
  import type {ActionItems} from '@/common/types';
  import AdminTableBulkActionsBar from '@/modules/admin-table/components/AdminTableBulkActionsBar.vue';
  import type {BulkAction} from '@/modules/elements/types/actions';
  import RunButton from '@/modules/import/run/RunButton.vue';
  import RunIndicator from '@/modules/import/run/RunIndicator.vue';
  import {runCounts} from '@/modules/import/run/run-format';
  import type {RunState, RunStatus} from '@/modules/import/run/run-state';
  import type {PlanBulkAction} from './types';

  type ImportPlan = CraftCms.Cms.Import.Data.ImportPlanIndexData;

  const {
    plans,
    label,
    canTrigger = false,
    bulkActions = [],
    actions,
    planUrl,
    isRunning,
  } = defineProps<{
    plans: ImportPlan[];
    /** Names the list for screen readers. */
    label: string;
    canTrigger?: boolean;
    /** What can be done to the selected plans; with none, plans can't be selected. */
    bulkActions?: PlanBulkAction[];
    /** Each plan's action menu. */
    actions: (plan: ImportPlan) => ActionItems;
    /** Each plan's edit page, if it has one. */
    planUrl: (plan: ImportPlan) => string | null;
    /** Whether the plan is running, or about to. */
    isRunning: (plan: ImportPlan) => boolean;
  }>();

  const emit = defineEmits<{
    run: [plan: ImportPlan];
  }>();

  /** The selected plans, by handle. */
  const selected = ref(new Set<string>());
  const selectedPlans = computed(() =>
    plans.filter((plan) => selected.value.has(plan.handle))
  );

  function select(plan: ImportPlan, checked: boolean): void {
    const next = new Set(selected.value);

    if (checked) {
      next.add(plan.handle);
    } else {
      next.delete(plan.handle);
    }

    selected.value = next;
  }

  function selectAll(checked: boolean): void {
    selected.value = checked
      ? new Set(plans.map((plan) => plan.handle))
      : new Set();
  }

  const selectable = computed(() => bulkActions.length > 0);

  const bulkBarActions = computed<BulkAction[]>(() =>
    bulkActions
      .map((action) => ({
        action,
        plans: selectedPlans.value.filter(
          (plan) => action.appliesTo?.(plan) ?? true
        ),
      }))
      .filter(({plans}) => plans.length > 0)
      .map(({action, plans}) => ({
        key: action.key,
        label: action.label,
        destructive: action.destructive,
        variant: action.destructive ? 'danger' : undefined,
        onClick: () => {
          selected.value = new Set();
          action.perform(plans);
        },
      }))
  );

  // a plan filtered out of the list can't stay selected, unseen
  watch(
    () => plans,
    (plans) => {
      const handles = new Set(plans.map((plan) => plan.handle));
      const kept = [...selected.value].filter((handle) => handles.has(handle));

      if (kept.length !== selected.value.size) {
        selected.value = new Set(kept);
      }
    }
  );

  function headingId(plan: ImportPlan): string {
    return `import-plan-${plan.handle}`;
  }

  function stepCountLabel(plan: ImportPlan): string {
    return t('{count, plural, =0 {No steps} =1 {# step} other {# steps}}', {
      count: plan.stepCount,
    });
  }

  /** How far a running plan has got, or -1 while that isn't known yet. */
  function runProgress(plan: ImportPlan): number {
    return plan.running && plan.progress !== null ? plan.progress : -1;
  }

  /** A run that's only just been asked for is pending, whatever its last run came to. */
  function runStatus(plan: ImportPlan): RunStatus {
    return plan.running
      ? ((plan.run?.status as RunStatus) ?? 'pending')
      : 'pending';
  }

  /** Whether the plan's run is under way, rather than just finished. */
  function inProgress(plan: ImportPlan): boolean {
    return isRunning(plan) && ['pending', 'running'].includes(runStatus(plan));
  }

  /** What the run under way has got to, as its line says. */
  function progressLabel(plan: ImportPlan): string {
    if (runStatus(plan) === 'pending') {
      return t('Waiting to run');
    }

    const progress = runProgress(plan);

    return progress < 0
      ? t('Running')
      : t('Running: {percent, number}% done', {percent: progress});
  }

  /** The run under way, once the server has started it, rather than the one before it. */
  function currentRun(plan: ImportPlan): RunState | null {
    return plan.running ? lastRun(plan) : null;
  }

  /** The plan's last run, once it has one. */
  function lastRun(plan: ImportPlan): RunState | null {
    return (plan.run as RunState | null) ?? null;
  }

  /** How many of the last run's items failed. */
  function lastRunFailures(run: RunState): number {
    return runCounts(run).failed;
  }

  /** Double-clicking a row opens its edit page in a slideout, as an element index does. */
  function openFromRow(event: MouseEvent, url: string | null): void {
    const target = event.target instanceof Element ? event.target : null;

    if (!url || target?.closest('a, button, input, [role="button"]')) {
      return;
    }

    event.stopPropagation();
    void openSlideout(url);
  }
</script>

<template>
  <div class="plan-list" :class="{'plan-list--selectable': selectable}">
    <div class="plan-list__toolbar">
      <craft-checkbox
        v-if="selectable"
        class="plan-list__select-all"
        label-sr-only
        .checked="plans.length > 0 && selected.size === plans.length"
        .indeterminate="selected.size > 0 && selected.size < plans.length"
        @change="selectAll(($event.target as HTMLInputElement).checked)"
        ><label slot="label">{{ t('Select all') }}</label></craft-checkbox
      >
      <slot name="toolbar-filters"></slot>
    </div>

    <ul class="plan-list__plans" :aria-label="label">
      <li
        v-for="plan in plans"
        :key="plan.handle"
        class="plan-list__plan"
        :class="{'plan-list__plan--selected': selected.has(plan.handle)}"
        @dblclick="openFromRow($event, planUrl(plan))"
      >
        <article :aria-labelledby="headingId(plan)">
          <div class="plan-list__header">
            <craft-checkbox
              v-if="selectable"
              class="plan-list__select"
              label-sr-only
              .checked="selected.has(plan.handle)"
              @change="
                select(plan, ($event.target as HTMLInputElement).checked)
              "
              ><label slot="label">{{
                t('Select {label}', {label: plan.name})
              }}</label></craft-checkbox
            >
            <div class="plan-list__title">
              <h3 :id="headingId(plan)" class="plan-list__name">
                <CpLink v-if="planUrl(plan)" :href="planUrl(plan)!">{{
                  plan.name
                }}</CpLink>
                <template v-else>{{ plan.name }}</template>
                <craft-badge
                  v-if="!plan.editable"
                  class="plan-list__code"
                  size="small"
                  no-prefix
                  >{{ t('Code') }}</craft-badge
                >
              </h3>
              <p
                v-if="plan.description"
                class="plan-list__description text-quiet"
              >
                {{ plan.description }}
              </p>
              <p
                v-if="inProgress(plan)"
                class="plan-list__last-run text-quiet"
                aria-live="polite"
              >
                <span class="plan-list__last-run-status">
                  <RunIndicator
                    :status="runStatus(plan)"
                    :progress="runProgress(plan)"
                  />
                </span>
                <span>{{ progressLabel(plan) }}</span>
                <template v-if="currentRun(plan)">
                  <span class="plan-list__last-run-bullet" aria-hidden="true"
                    >•</span
                  >
                  <CpLink :href="currentRun(plan)!.url">{{
                    t('View run')
                  }}</CpLink>
                </template>
              </p>
              <p
                v-else-if="lastRun(plan)"
                class="plan-list__last-run text-quiet"
              >
                <span class="plan-list__last-run-status">
                  <RunIndicator
                    :status="lastRun(plan)!.status"
                    :progress="lastRun(plan)!.progress"
                  />
                </span>
                <span :title="lastRun(plan)!.started.title">{{
                  t('Last run {date}', {date: lastRun(plan)!.started.label})
                }}</span>
                <template v-if="lastRunFailures(lastRun(plan)!)">
                  <span class="plan-list__last-run-bullet" aria-hidden="true"
                    >•</span
                  >
                  <span class="plan-list__last-run-failed">{{
                    t('{count, number} Failed', {
                      count: lastRunFailures(lastRun(plan)!),
                    })
                  }}</span>
                </template>
                <span class="plan-list__last-run-bullet" aria-hidden="true"
                  >•</span
                >
                <CpLink :href="lastRun(plan)!.url">{{ t('View run') }}</CpLink>
              </p>
            </div>
            <span class="plan-list__meta">
              <craft-copy-attribute
                class="plan-list__handle"
                :value="plan.handle"
                >{{ plan.handle }}</craft-copy-attribute
              >
              <span class="plan-list__step-count">{{
                stepCountLabel(plan)
              }}</span>
            </span>
            <span class="plan-list__run">
              <RunButton
                v-if="canTrigger"
                :name="plan.name"
                :running="isRunning(plan)"
                :status="runStatus(plan)"
                :progress="runProgress(plan)"
                @run="emit('run', plan)"
              />
            </span>
            <span class="plan-list__actions">
              <ActionMenu
                v-if="actions(plan).length"
                :label="t('Actions for {item}', {item: plan.name})"
                :actions="actions(plan)"
              />
            </span>
          </div>
        </article>
      </li>
    </ul>

    <div v-if="selected.size && selectable" class="plan-list__bulk">
      <AdminTableBulkActionsBar
        :selected-ids="[...selected]"
        :actions="bulkBarActions"
        @clear="selected = new Set()"
      />
    </div>
  </div>
</template>

<style scoped>
  .plan-list {
    /* the container's padding, so the checkboxes start where its content does */
    --_edge: var(--cp-container-padding, var(--c-spacing-md));
    --_gap: var(--c-spacing-md);
    /* past the checkboxes, so the plan names stand clear of them */
    --_select-gap: var(--c-spacing-lg);
    --_control: var(--c-size-control-sm);
    /* room either side of the run column */
    --_run-inset: var(--c-spacing-lg);
    container-type: inline-size;
    display: grid;
    gap: 0;
  }

  /* the select-all box sits over the plans' boxes, with the filters where their names start */
  .plan-list__toolbar {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-md);
    min-block-size: var(--c-size-header);
    padding-inline: var(--_edge);
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
  }

  .plan-list__select-all {
    margin-inline-end: calc(var(--_select-gap) - var(--c-spacing-md));
  }

  .plan-list__run,
  .plan-list__actions {
    display: inline-grid;
    flex: none;
    place-items: center;
    inline-size: var(--_control);
  }

  .plan-list__plans {
    margin: 0;
    padding: 0;
    list-style: none;
    /* the row above the list rules its top */
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
  }

  .plan-list__plan + .plan-list__plan {
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  .plan-list__plan--selected {
    background-color: var(--c-color-accent-fill-quiet);
  }

  /*
   * Every control shares the plan name's row, centred on it, with the description below
   * the name. Columns are sized by what's in them, so a list without checkboxes has no
   * room left for them; each item brings its own gap for the same
   * reason.
   */
  .plan-list__header {
    display: grid;
    grid-template-columns:
      [select] auto [title] minmax(0, 1fr)
      [handle] auto [count] auto [run] auto [actions] auto [end];
    align-items: center;
    padding-inline: var(--_edge);
    padding-block: var(--c-spacing-lg);
  }

  .plan-list__header > *,
  .plan-list__meta > *,
  .plan-list__name {
    grid-row: 1;
  }

  .plan-list__select {
    grid-column: select;
  }

  .plan-list__name,
  .plan-list__handle {
    margin-inline-end: var(--_gap);
  }

  .plan-list__select {
    margin-inline-end: var(--_select-gap);
  }

  .plan-list__title,
  .plan-list__meta {
    display: contents;
  }

  .plan-list__name {
    grid-column: title;
    display: flex;
    align-items: center;
    gap: var(--c-spacing-md);
    margin-block: 0;
  }

  .plan-list__code {
    flex: none;
  }

  .plan-list__description {
    grid-row: 2;
    grid-column: title;
    margin-block: var(--c-spacing-2xs) 0;
    margin-inline: 0 var(--_gap);
  }

  /* the last run, under the description */
  .plan-list__last-run {
    grid-row: 3;
    grid-column: title;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-xs) var(--c-spacing-sm);
    margin-block: var(--c-spacing-sm) 0;
    margin-inline: 0 var(--_gap);
    font-size: var(--c-text-sm);
  }

  /* as small as the line's text */
  .plan-list__last-run-status {
    display: inline-flex;
    --c-size-control-sm: 1rem;
    --c-run-indicator-stroke-width: 1.5px;
  }

  /* a part of its own, so the gap either side of it is the same */
  .plan-list__last-run-bullet {
    color: var(--c-text-quiet);
  }

  .plan-list__last-run-failed {
    color: var(--c-color-danger-on-quiet);
    font-weight: var(--font-weight-semibold);
  }

  .plan-list__handle {
    grid-column: handle;
  }

  .plan-list__step-count {
    grid-column: count;
  }

  .plan-list__run {
    grid-column: run;
    margin-inline: var(--_run-inset) calc(var(--_gap) + var(--_run-inset) / 2);
  }

  .plan-list__actions {
    grid-column: actions;
  }

  .plan-list__step-count {
    margin-inline-end: calc(var(--_gap) + var(--c-spacing-md));
    inline-size: 4.5rem;
    color: var(--c-color-on-quiet);
    font-size: var(--c-text-sm);
    text-align: end;
  }

  /* stays in view at the bottom of the window while plans are selected, as an admin table's footer does */
  .plan-list__bulk {
    /* its rule lands on the list's last one when scrolled to the end */
    margin-block-start: -1px;
    position: sticky;
    inset-block-end: 0;
    z-index: 1;
    display: flex;
    align-items: center;
    min-block-size: var(--cp-footer-height);
    padding-inline: var(--_edge);
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
    background-color: var(--c-surface-default);
  }

  /* Narrow, a plan's handle and step count drop below its title. */
  @container (inline-size < 48rem) {
    .plan-list > * {
      --_gap: var(--c-spacing-sm);
      --_select-gap: var(--c-spacing-md);
      --_run-inset: var(--c-spacing-sm);
    }

    /* the handle and step count drop below the description, from the title's column */
    .plan-list__meta {
      display: flex;
      flex-wrap: wrap;
      grid-row: 4;
      grid-column: title / end;
      align-items: center;
      gap: var(--c-spacing-md);
      margin-block-start: var(--c-spacing-md);
    }

    .plan-list__handle {
      margin-inline-end: 0;
    }

    .plan-list__step-count {
      margin-inline-end: 0;
      inline-size: auto;
    }
  }
</style>
