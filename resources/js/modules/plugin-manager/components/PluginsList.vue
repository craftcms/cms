<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {computed, h, shallowReactive} from 'vue';
  import AdminTable from '@/modules/admin-table/components/AdminTable.vue';
  import type {
    PluginInfo,
    PluginLicenseResponseData,
  } from '@/modules/plugin-manager/types/plugins';
  import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
  import {useCraftTable} from '@/common/table/craftTable';
  import PluginDetails from '@/modules/plugin-manager/components/PluginDetails.vue';
  import PluginStatus from '@/modules/plugin-manager/components/PluginStatus.vue';
  import PluginActionMenu from '@/modules/plugin-manager/components/PluginActionMenu.vue';
  import {useRowActionUpdates} from '@/modules/admin-table/useRowActionUpdates';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';

  const props = withDefaults(
    defineProps<{
      pluginInfo: Record<string, PluginInfo>;
      /**
       * License details from Craft's API, fetched after the page loads. They
       * add to each plugin's info, and its license key replaces the stored
       * one, which may be an environment variable.
       */
      licenseInfo?: Record<string, PluginLicenseResponseData>;
      readOnly?: boolean;
    }>(),
    {licenseInfo: () => ({})}
  );

  const {announce} = useAnnouncer();
  const errors = shallowReactive<string[]>([]);
  const errorSummary = t('An error occurred.');

  const pageRows = computed(() =>
    Object.entries(props.pluginInfo).map(([handle, value]) => ({
      ...value,
      handle,
    }))
  );

  const {rows, handleStateChange: updateRow} = useRowActionUpdates(pageRows, {
    key: (plugin) => plugin.handle,
    fromResponse: (data) => data.plugin as PluginInfo | undefined,
  });

  // License details win over the page's info, but not over an action's
  // response, which is newer than both. An updated row is a new object.
  const plugins = computed(() =>
    rows.value.map((plugin, index) => {
      const license = props.licenseInfo[plugin.handle];
      if (!license) {
        return plugin;
      }
      return plugin === pageRows.value[index]
        ? {...plugin, ...license}
        : {...license, ...plugin, licenseKey: license.licenseKey};
    })
  );

  const columnHelper = createCraftColumnHelper<PluginInfo>();
  const table = useCraftTable({
    state: {
      get columnVisibility() {
        return {
          details: true,
          status: true,
          actions: !props.readOnly,
        };
      },
    },
    get columns() {
      return [
        columnHelper.display({
          id: 'details',
          header: t('Plugin'),
          // Descriptions wrap, or the longest would set the table's width.
          meta: {wrap: true},
          cell: ({row}) => h(PluginDetails, {plugin: row.original}),
        }),
        columnHelper.display({
          id: 'status',
          header: t('Status'),
          meta: {
            trackSize: 'minmax(280px, 20%)',
          },
          cell: ({row}) =>
            h(PluginStatus, {
              plugin: row.original,
            }),
        }),
        columnHelper.actions(
          ({row}) => [h(PluginActionMenu, {plugin: row.original})],
          {
            meta: {
              trackSize: '60px',
            },
          }
        ),
      ];
    },
    get data() {
      return plugins.value;
    },
  });

  function handleStateChange(event: CustomEvent) {
    if (event.detail?.state === 'loading') {
      errors.length = 0;
    }

    if (event.detail?.state === 'error') {
      const message: string = event.detail.message ?? t('Request failed');
      errors.push(message);
      // Focus stays in the row, so say what failed, not only that something
      // did. Its first line, since a server error can run to pages.
      announce(`${errorSummary} ${message.split('\n')[0]}`);
    }

    updateRow(event);
  }
</script>

<template>
  <div>
    <div v-if="errors.length" class="action-errors">
      <craft-callout
        v-for="(error, index) in errors"
        :key="index"
        variant="danger"
      >
        <strong>{{ errorSummary }}</strong>
        <div
          class="action-error-message"
          role="region"
          tabindex="0"
          :aria-label="errorSummary"
        >
          {{ error }}
        </div>
      </craft-callout>
    </div>
    <AdminTable :table="table" @craft-state-change="handleStateChange">
      <template #empty-row>
        <craft-empty
          icon="plugin"
          :label="t('There are no available plugins.')"
        ></craft-empty>
      </template>
    </AdminTable>
  </div>
</template>

<style scoped lang="scss">
  craft-pane,
  .action-errors,
  .action-error-message {
    min-inline-size: 0;
  }

  .action-errors {
    display: grid;
    gap: var(--c-spacing-md);
    padding: var(--c-spacing-md);
    overflow-wrap: anywhere;
  }

  .action-error-message {
    margin-block-start: var(--c-spacing-sm);
    max-block-size: min(200px, 40dvh);
    overflow: auto;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    user-select: text;
  }
</style>
