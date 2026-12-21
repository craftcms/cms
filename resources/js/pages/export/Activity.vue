<script setup lang="ts">
  /**
   * The export plans' runs, newest first, or one plan's: how each went, when
   * it was started and by whom, how many rows it exported, and its file while
   * it's kept.
   */
  import {t} from '@craftcms/ui';
  import CraftSelectRich from '@craftcms/ui/vue/CraftSelectRich.vue';
  import {router} from '@inertiajs/vue3';
  import {computed, h} from 'vue';
  import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
  import AdminTable from '@/modules/admin-table/components/AdminTable.vue';
  import type {AdminTableStatusOption} from '@/modules/admin-table/types';
  import ExportRunFile from '@/modules/export/ExportRunFile.vue';
  import ExportRunStatus from '@/modules/export/ExportRunStatus.vue';
  import {
    statusLabel,
    useRunUpdates,
    type ExportRun,
    type ExportRunStatus as Status,
  } from '@/modules/export/runs';

  type ListedRun = ExportRun & {
    plan: {name: string; url: string | null};
  };

  const props = defineProps<{
    runs: ListedRun[];
    /** Each plan's name and handle, for narrowing the list to one. */
    plans: Array<{label: string; value: string}>;
    /** The handle of the plan the list is narrowed to. */
    plan: string | null;
  }>();

  useRunUpdates(() => props.runs, ['runs']);

  const planOptions = computed(() => [
    {label: t('All plans'), value: ''},
    ...props.plans,
  ]);

  function filterByPlan(handle: string): void {
    router.get(window.location.pathname, handle ? {plan: handle} : {}, {
      preserveState: true,
      preserveScroll: true,
      replace: true,
    });
  }

  const statusFilterOptions: AdminTableStatusOption[] = [
    {value: '', label: t('All statuses')},
    {value: 'pending', label: t('Waiting to run'), fill: 'neutral'},
    {value: 'running', label: t('Running'), fill: 'info'},
    {value: 'successful', label: t('Successful'), fill: 'success'},
    {value: 'failed', label: t('Failed'), fill: 'danger'},
  ] satisfies Array<AdminTableStatusOption & {value: Status | ''}>;

  const columnHelper = createCraftColumnHelper<ListedRun>();
  const columns = [
    columnHelper.accessor((run) => run.plan.name, {
      id: 'plan',
      header: t('Plan'),
      enableSorting: true,
      meta: {cellTag: 'th'},
      cell: ({row}) =>
        row.original.plan.url
          ? h('a', {href: row.original.plan.url, class: 'font-bold'}, [
              row.original.plan.name,
            ])
          : h('span', {class: 'font-bold'}, [row.original.plan.name]),
    }),
    columnHelper.accessor((run) => run.started.title, {
      id: 'started',
      header: t('Started'),
      cell: ({row}) =>
        h('span', {title: row.original.started.title}, [
          row.original.started.label,
        ]),
    }),
    columnHelper.accessor((run) => run.user ?? '', {
      id: 'startedBy',
      header: t('Started by'),
      enableSorting: true,
      cell: ({row}) => row.original.user ?? '—',
    }),
    columnHelper.accessor((run) => statusLabel(run), {
      id: 'status',
      header: t('Status'),
      enableSorting: true,
      cell: ({row}) => h(ExportRunStatus, {run: row.original}),
    }),
    columnHelper.accessor((run) => run.exported, {
      id: 'rows',
      header: t('Rows'),
      enableSorting: true,
    }),
    columnHelper.accessor((run) => run.sizeLabel ?? '', {
      id: 'size',
      header: t('Size'),
      cell: ({row}) => row.original.sizeLabel ?? '—',
    }),
    columnHelper.display({
      id: 'file',
      header: t('File'),
      cell: ({row}) => h(ExportRunFile, {run: row.original}),
    }),
  ];
</script>

<template>
  <div class="@container">
    <div class="export-activity__filters">
      <CraftSelectRich
        :model-value="plan ?? ''"
        :options="planOptions"
        :label="t('Plan')"
        label-sr-only
        @update:model-value="filterByPlan(String($event ?? ''))"
      />
    </div>
    <AdminTable
      appearance="flush"
      :rows="runs"
      :columns="columns"
      storage-key="export-runs"
      :status-filter-options="statusFilterOptions"
      :get-row-status="(run: ListedRun) => run.status"
      :show-footer="false"
    >
      <template #empty-row>
        <craft-empty
          :label="
            plan
              ? t('This export plan hasn’t been run yet.')
              : t('No export plans have been run yet.')
          "
        ></craft-empty>
      </template>
    </AdminTable>
  </div>
</template>

<style scoped>
  .export-activity__filters {
    display: grid;
    justify-content: start;
    padding-inline: var(--cp-container-padding);
    padding-block-start: var(--c-spacing-md);
  }
</style>
