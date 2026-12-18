<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/tab/tab';
  import '@craftcms/ui/components/tabs/tabs';
  import {actionClient, t} from '@craftcms/ui';
  import {computed, ref, watch} from 'vue';
  import {router, usePoll} from '@inertiajs/vue3';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import type {ActionItems} from '@/common/types';
  import {
    showError,
    showMessagesFromResponse,
  } from '@/modules/messages/messages';
  import PlanList from '@/modules/import/plans/PlanList.vue';
  import type {PlanBulkAction} from '@/modules/import/plans/types';
  import {
    create,
    destroy,
    duplicate,
    edit,
    run,
  } from '@actions/Import/ImportPlansController';

  type ImportPlan = CraftCms.Cms.Import.Data.ImportPlanIndexData;

  const props = defineProps<{
    canSave: boolean;
    canDelete: boolean;
    canTrigger: boolean;
    editableImportPlans: Array<ImportPlan>;
    nonEditableImportPlans: Array<ImportPlan>;
  }>();

  function planUrl(plan: ImportPlan): string {
    return edit({handle: plan.handle}).url;
  }

  /** What a run is posted with: a saved plan by its uid, one registered in code by its handle. */
  function runBody(plan: ImportPlan): Record<string, string | null> {
    return plan.editable ? {uid: plan.uid} : {handle: plan.handle};
  }

  /** Plans whose run request is still in flight, before the server reports them running. */
  const starting = ref(new Set<string>());

  function isRunning(plan: ImportPlan): boolean {
    return plan.running || starting.value.has(plan.handle);
  }

  function markStarting(plans: ImportPlan[], value: boolean): void {
    const next = new Set(starting.value);
    plans.forEach((plan) =>
      value ? next.add(plan.handle) : next.delete(plan.handle)
    );
    starting.value = next;
  }

  /** Starts a run, then follows it to its page, unless it's to run in the background. */
  function startRun(plan: ImportPlan, background = false): void {
    if (isRunning(plan)) {
      return;
    }

    router.post(
      run().url,
      {...runBody(plan), background},
      {
        preserveScroll: true,
        onStart: () => markStarting([plan], true),
        onFinish: () => markStarting([plan], false),
      }
    );
  }

  /**
   * Runs the selected plans that aren't running yet, one request at a time, as each is
   * its own run, then reloads the plans once for their running state.
   */
  async function runSelected(selected: ImportPlan[]): Promise<void> {
    const plans = selected.filter((plan) => !isRunning(plan));

    if (!plans.length) {
      return;
    }

    markStarting(plans, true);

    for (const plan of plans) {
      try {
        // each says it started, with its own Cancel
        const {data} = await actionClient.post(run().url, {
          ...runBody(plan),
          background: true,
        });
        showMessagesFromResponse(data);
      } catch (error: any) {
        showError(
          t('Couldn’t run “{name}”: {message}', {
            name: plan.name,
            message:
              error?.response?.data?.message ?? t('A server error occurred.'),
          })
        );
      }
    }

    router.reload({
      only: ['editableImportPlans', 'nonEditableImportPlans'],
      onFinish: () => markStarting(plans, false),
    });
  }

  /** What can be done to the selected plans: run any, and duplicate or delete the editable ones. */
  const bulkActions = computed<PlanBulkAction[]>(() => {
    const actions: PlanBulkAction[] = [];

    if (props.canTrigger) {
      actions.push({
        key: 'run',
        label: t('Run'),
        perform: (plans) => void runSelected(plans),
      });
    }

    if (props.canSave) {
      actions.push({
        key: 'duplicate',
        label: t('Duplicate'),
        appliesTo: (plan) => plan.editable,
        perform: (plans) =>
          router.post(
            duplicate().url,
            {uids: plans.map((plan) => plan.uid)},
            {preserveScroll: true}
          ),
      });
    }

    if (props.canDelete) {
      actions.push({
        key: 'delete',
        label: t('Delete'),
        appliesTo: (plan) => plan.editable,
        destructive: true,
        perform: (plans) => {
          if (
            !window.confirm(
              plans.length === 1
                ? t('Are you sure you want to delete “{name}”?', {
                    name: plans[0]!.name,
                  })
                : t(
                    'Are you sure you want to delete these {count, number} import plans?',
                    {count: plans.length}
                  )
            )
          ) {
            return;
          }

          router.delete(destroy().url, {
            data: {uids: plans.map((plan) => plan.uid)},
            preserveScroll: true,
          });
        },
      });
    }

    return actions;
  });

  /** Keeps the plans' running state current while one runs, so a finished run gets its button back. */
  const poll = usePoll(
    2000,
    {only: ['editableImportPlans', 'nonEditableImportPlans']},
    {autoStart: false}
  );

  watch(
    () =>
      [...props.editableImportPlans, ...props.nonEditableImportPlans].some(
        (plan) => plan.running
      ),
    (running) => (running ? poll.start() : poll.stop()),
    {immediate: true}
  );

  /** Runs a plan without leaving the plans, for those who can run them. */
  function backgroundRun(plan: ImportPlan): ActionItems {
    return props.canTrigger
      ? [
          {
            type: 'button',
            label: t('Run in the background'),
            disabled: isRunning(plan),
            onClick: () => startRun(plan, true),
          },
        ]
      : [];
  }

  function editableActions(plan: ImportPlan): ActionItems {
    const actions: ActionItems = [
      {type: 'link', label: t('Edit'), href: planUrl(plan)},
      {type: 'link', label: t('View activity'), href: plan.runsUrl},
      ...backgroundRun(plan),
    ];

    if (props.canSave) {
      actions.push({
        type: 'button',
        label: t('Duplicate'),
        onClick: () => router.post(duplicate().url, {uid: plan.uid}),
      });
    }

    if (props.canDelete) {
      actions.push({
        type: 'button',
        label: t('Delete'),
        variant: 'danger',
        onClick: () => {
          if (
            !window.confirm(
              t('Are you sure you want to delete “{name}”?', {name: plan.name})
            )
          ) {
            return;
          }
          router.delete(destroy().url, {data: {uid: plan.uid}});
        },
      });
    }

    return actions;
  }

  function planActions(plan: ImportPlan): ActionItems {
    return plan.editable
      ? editableActions(plan)
      : [
          {type: 'link', label: t('View'), href: planUrl(plan)},
          {type: 'link', label: t('View activity'), href: plan.runsUrl},
          ...backgroundRun(plan),
        ];
  }

  const collator = new Intl.Collator(undefined, {numeric: true});

  function byName(plans: ImportPlan[]): ImportPlan[] {
    return [...plans].sort((a, b) => collator.compare(a.name, b.name));
  }

  type PlanFilter = 'all' | 'editable' | 'code';

  const filter = ref<PlanFilter>('all');

  const allPlans = computed(() => [
    ...props.editableImportPlans,
    ...props.nonEditableImportPlans,
  ]);

  const filters = computed(
    (): Array<{
      value: PlanFilter;
      label: string;
      disabled?: boolean;
    }> => [
      {value: 'all', label: t('All')},
      {
        value: 'editable',
        label: t('Editable'),
        disabled: !props.editableImportPlans.length,
      },
      {
        value: 'code',
        label: t('Code'),
        disabled: !props.nonEditableImportPlans.length,
      },
    ]
  );

  // a filter left with nothing in it, e.g. once its last plan is deleted, shows them all again
  watch(
    () => filters.value.find((chip) => chip.value === filter.value)?.disabled,
    (disabled) => {
      if (disabled) {
        filter.value = 'all';
      }
    }
  );

  /** Only worth showing when there's a choice between the two kinds of plan. */
  const showTabs = computed(
    () =>
      props.editableImportPlans.length > 0 &&
      props.nonEditableImportPlans.length > 0
  );

  const filterIndex = computed(() =>
    filters.value.findIndex((option) => option.value === filter.value)
  );

  function onFilterShown(event: Event): void {
    const index = (event.target as {selectedIndex?: number}).selectedIndex;
    const option = index === undefined ? undefined : filters.value[index];

    if (option) {
      filter.value = option.value;
    }
  }

  const plans = computed(() =>
    byName(
      filter.value === 'editable'
        ? props.editableImportPlans
        : filter.value === 'code'
          ? props.nonEditableImportPlans
          : allPlans.value
    )
  );
</script>

<template>
  <LayoutSlot v-if="canSave" name="content-actions">
    <CpButtonLink variant="primary" icon="plus" :href="create()">
      {{ t('New import plan') }}
    </CpButtonLink>
  </LayoutSlot>

  <CpContainer>
    <template #full>
      <PlanList
        v-if="plans.length"
        :plans="plans"
        :label="t('Import plans')"
        :can-trigger="canTrigger"
        :bulk-actions="bulkActions"
        :actions="planActions"
        :plan-url="planUrl"
        :is-running="isRunning"
        @run="startRun"
      >
        <!-- tabs that name no panels: each shows the list below differently -->
        <template v-if="showTabs" #toolbar-filters>
          <craft-tabs
            class="plan-tabs__strip"
            :label="t('Show import plans')"
            sync-location-hash="false"
            .selectedIndex="filterIndex"
            @craft-tab-show="onFilterShown"
          >
            <craft-tab
              v-for="option in filters"
              :key="option.value"
              slot="tab"
              :controls="`plan-tab-${option.value}`"
              :disabled="option.disabled || undefined"
            >
              {{ option.label }}
            </craft-tab>
          </craft-tabs>
        </template>
      </PlanList>
      <craft-empty
        v-else
        appearance="fill"
        :label="t('No import plans yet.')"
        icon="light/upload"
      />
    </template>
  </CpContainer>
</template>

<style scoped>
  .plan-tabs__strip {
    margin-block-end: -1px;
    /* the first label, not its tab's padding, lines up with the plans' names */
    margin-inline-start: calc(-1 * var(--c-tab-padding-inline, 0px));
    /* no panels follow, so no gap or rule for them */
    --c-tabs-gap: 0;
    --c-tabs-border: transparent;
  }
</style>
