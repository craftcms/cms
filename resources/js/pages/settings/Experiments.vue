<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {computed, h, shallowReactive} from 'vue';
  import AdminTable from '@/modules/admin-table/components/AdminTable.vue';
  import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
  import {useCraftTable} from '@/common/table/craftTable';
  import CpContainer from '@/common/components/CpContainer.vue';
  import RowActionMenu from '@/modules/admin-table/components/RowActionMenu.vue';
  import {useRowActionUpdates} from '@/modules/admin-table/useRowActionUpdates';
  import type {ActionItem} from '@/common/types';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {
    install,
    uninstall,
  } from '@actions/Settings/ExperimentsSettingsController';

  interface ExperimentInfo {
    handle: string;
    name: string;
    descriptionHtml: string | null;
    links: {label: string; url: string}[];
    hasMigrations: boolean;
    isInstalled: boolean;
  }

  const props = withDefaults(
    defineProps<{
      experiments: ExperimentInfo[];
      readOnly?: boolean;
    }>(),
    {readOnly: false}
  );

  const {announce} = useAnnouncer();
  const {rows, handleStateChange: updateRow} = useRowActionUpdates(
    () => props.experiments,
    {
      key: (experiment) => experiment.handle,
      fromResponse: (data) => data.experiment as ExperimentInfo | undefined,
    }
  );
  const errors = shallowReactive<string[]>([]);
  const errorSummary = t('An error occurred.');

  function actions(experiment: ExperimentInfo): ActionItem[] {
    if (!experiment.isInstalled) {
      return [
        {
          icon: 'plus',
          label: t('Install'),
          action: {
            type: 'http',
            url: install({handle: experiment.handle}).url,
          },
        },
      ];
    }

    return [
      {
        icon: 'xmark',
        label: t('Uninstall'),
        variant: 'danger',
        action: {
          type: 'http',
          url: uninstall({handle: experiment.handle}).url,
          confirm: {
            label: t('Uninstall {name}', {name: experiment.name}),
            message: t(
              'Are you sure you want to uninstall {name}? Its database changes will be undone, and any data it stored will be deleted.',
              {name: experiment.name}
            ),
            confirmLabel: t('Uninstall'),
          },
        },
      },
    ];
  }

  function handleStateChange(event: CustomEvent) {
    if (event.detail?.state === 'loading') {
      errors.length = 0;
    }

    if (event.detail?.state === 'error') {
      const message: string = event.detail.message ?? t('Request failed');
      errors.push(message);
      announce(`${errorSummary} ${message.split('\n')[0]}`);
    }

    updateRow(event);
  }

  const columnHelper = createCraftColumnHelper<ExperimentInfo>();
  const table = useCraftTable({
    state: {
      get columnVisibility() {
        return {details: true, status: true, actions: !props.readOnly};
      },
    },
    get columns() {
      return [
        columnHelper.display({
          id: 'details',
          header: t('Experiment'),
          meta: {wrap: true},
          cell: ({row}) =>
            h('div', {class: 'experiment'}, [
              h('h2', row.original.name),
              row.original.descriptionHtml
                ? h('p', {innerHTML: row.original.descriptionHtml})
                : null,
              row.original.links.length
                ? h(
                    'ul',
                    {class: 'experiment__links'},
                    row.original.links.map((link) =>
                      h('li', [
                        h(
                          'a',
                          {
                            href: link.url,
                            target: '_blank',
                            rel: 'noopener',
                            class: 'experiment__link',
                          },
                          [
                            link.label,
                            h('craft-icon', {
                              name: 'arrow-up-right-from-square',
                            }),
                            h(
                              'span',
                              {class: 'sr-only'},
                              t('Opens in a new window')
                            ),
                          ]
                        ),
                      ])
                    )
                  )
                : null,
            ]),
        }),
        columnHelper.display({
          id: 'status',
          header: t('Status'),
          meta: {trackSize: 'minmax(160px, 15%)'},
          cell: ({row}) =>
            row.original.isInstalled
              ? h('craft-badge', {fill: 'success'}, t('Installed'))
              : h('craft-badge', t('Not Installed')),
        }),
        columnHelper.actions(
          ({row}) => [
            h(RowActionMenu, {
              actions: actions(row.original),
              name: row.original.name,
              label: t('Actions for {name}', {name: row.original.name}),
            }),
          ],
          {meta: {trackSize: '60px'}}
        ),
      ];
    },
    get data() {
      return rows.value;
    },
  });

  const hasExperiments = computed(() => props.experiments.length > 0);
</script>

<template>
  <CpContainer>
    <div class="grid gap-3">
      <craft-callout variant="warning">
        {{
          t(
            'These are in-development features that could change before landing in a stable release, or go away entirely. Install with caution!'
          )
        }}
      </craft-callout>
      <craft-callout v-for="(error, i) in errors" :key="i" variant="danger">
        <strong>{{ errorSummary }}</strong>
        <div>{{ error }}</div>
      </craft-callout>
      <AdminTable :table="table" @craft-state-change="handleStateChange">
        <template #empty-row>
          <craft-empty
            v-if="!hasExperiments"
            icon="flask"
            :label="t('No experiments are available.')"
          ></craft-empty>
        </template>
      </AdminTable>
    </div>
  </CpContainer>
</template>

<style scoped lang="scss">
  :deep(.experiment) {
    max-width: 80ch;
    display: grid;
    gap: var(--c-spacing-xs);
    padding: var(--c-spacing-md);
  }

  :deep(.experiment h2) {
    margin: 0;
  }

  :deep(.experiment__links) {
    display: flex;
    flex-wrap: wrap;
    gap: var(--c-spacing-md);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  :deep(.experiment__link) {
    display: inline-flex;
    align-items: center;
    gap: var(--c-spacing-xs);
  }
</style>
