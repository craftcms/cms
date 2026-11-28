<script setup lang="ts">
  import {computed} from 'vue';
  import {actionClient, t} from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import {index as dashboardIndex} from '@actions/Dashboard/DashboardController';
  import {
    store as storeTab,
    rename as renameTabAction,
    reorder as reorderTabs,
    deleteMethod as deleteTabAction,
    moveWidget,
  } from '@actions/Dashboard/DashboardTabsController';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {useMessages} from '@/modules/messages/useMessages';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import Widget from '@/modules/dashboard/Widget.vue';
  import WidgetManager from '@/modules/dashboard/WidgetManager.vue';
  import {useDashboard} from '@/modules/dashboard/useDashboard';
  import type {DashboardWidget, WidgetType} from '@/modules/dashboard/types';
  import {widgetName} from '@/modules/dashboard/widgetName';
  import CpContainer from '@/common/components/CpContainer.vue';

  /** A tab of the user's dashboard. `own` is set for tabs they added. */
  type DashboardTab = {key: string; name: string; own: boolean};

  const props = defineProps<{
    /** The selected tab's widgets. */
    widgets: DashboardWidget[];
    widgetTypes: Record<string, WidgetType>;
    widgetColors: CraftCms.Cms.Shared.Enums.Color[];
    dashboardTabs: DashboardTab[];
    selectedTab: string;
  }>();

  useAppLayout({title: t('Dashboard')});

  const {
    widgets,
    savedWidgets,
    container,
    ready,
    managing,
    busy,
    columns,
    deleted,
    actions,
    saved,
    cancel,
    remove,
    undo,
    reorder,
    resize,
    recolor,
    reset,
    refreshGrid,
    settingsToggled,
  } = useDashboard(props);

  const messages = useMessages();
  const {announce} = useAnnouncer();

  const selectedIndex = computed(() =>
    props.dashboardTabs.findIndex(({key}) => key === props.selectedTab)
  );
  const selected = computed(() => props.dashboardTabs[selectedIndex.value]!);

  /** Each widget manager row's tab: the selected one, as only its widgets are shown. */
  const widgetTabs = computed(() =>
    Object.fromEntries(
      savedWidgets.value.map((widget) => [widget.id, props.selectedTab])
    )
  );

  /**
   * Shows a tab, loading only its widgets. The first tab has the dashboard's
   * own URL; others add `?tab=`, so they can be linked to.
   */
  function showTab(key: string, reloadTabs = false) {
    router.get(
      dashboardIndex.url(
        undefined,
        key === props.dashboardTabs[0]?.key ? {} : {query: {tab: key}}
      ),
      {},
      {
        only: reloadTabs
          ? ['widgets', 'selectedTab', 'dashboardTabs']
          : ['widgets', 'selectedTab'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
      }
    );
  }

  function onTabShow(event: Event) {
    const index = (event.target as HTMLElement & {selectedIndex: number})
      .selectedIndex;
    const key = props.dashboardTabs[index]?.key;
    if (key && key !== props.selectedTab) showTab(key);
  }

  /** Posts a tab change, then reloads the tabs and the tab shown. */
  async function changeTabs(
    url: string,
    data: Record<string, unknown>,
    show?: string
  ): Promise<boolean> {
    if (busy.value) return false;

    busy.value = true;

    try {
      const response = await actionClient.post(url, data);
      showTab(show ?? response.data?.key ?? props.selectedTab, true);

      return true;
    } catch {
      messages.error(t('Couldn’t save the dashboard’s tabs.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  function askTabName(name: string): string | null {
    const value = window.prompt(t('Tab name'), name)?.trim();

    return value ? value : null;
  }

  async function addTab() {
    const name = askTabName('');
    if (name && (await changeTabs(storeTab.url(), {name}))) {
      announce(t('Added {name}.', {name}));
    }
  }

  async function renameTab() {
    const name = askTabName(selected.value.name);
    if (name) {
      await changeTabs(renameTabAction.url(), {key: selected.value.key, name});
    }
  }

  function moveTab(offset: -1 | 1) {
    const keys = props.dashboardTabs.map(({key}) => key);
    const from = selectedIndex.value;
    keys.splice(from + offset, 0, keys.splice(from, 1)[0]!);
    changeTabs(reorderTabs.url(), {keys});
  }

  async function removeTab() {
    const tab = selected.value;
    const count = savedWidgets.value.length;

    if (
      count &&
      !window.confirm(
        t(
          'Remove “{name}”? Its {num, number} {num, plural, =1{widget} other{widgets}} will be removed with it.',
          {name: tab.name, num: count}
        )
      )
    ) {
      return;
    }

    if (
      await changeTabs(
        deleteTabAction.url(),
        {key: tab.key},
        props.dashboardTabs.find(({key}) => key !== tab.key)?.key
      )
    ) {
      announce(t('“{name}” removed.', {name: tab.name}));
    }
  }

  const tabActions = computed(() => {
    const several = props.dashboardTabs.length > 1;

    return [
      {label: t('New tab'), icon: 'plus', onClick: addTab},
      ...(several
        ? [
            {type: 'hr' as const},
            {label: t('Rename'), icon: 'pencil', onClick: renameTab},
            {
              label: t('Move backward'),
              icon: 'arrow-left',
              disabled: selectedIndex.value === 0,
              onClick: () => moveTab(-1),
            },
            {
              label: t('Move forward'),
              icon: 'arrow-right',
              disabled: selectedIndex.value === props.dashboardTabs.length - 1,
              onClick: () => moveTab(1),
            },
            {
              label: t('Remove'),
              icon: 'trash',
              variant: 'danger',
              disabled: selected.value.key === 'main',
              disabledReason:
                selected.value.key === 'main'
                  ? t('The first tab can’t be removed.')
                  : null,
              onClick: removeTab,
            },
          ]
        : []),
    ];
  });

  /** Moves a widget to another tab, which takes it off this one. */
  async function move(widget: DashboardWidget, tab: string) {
    if (busy.value || tab === props.selectedTab) return;

    busy.value = true;

    try {
      await actionClient.post(moveWidget.url(), {id: widget.id, tab});
      cancel(widget.id);
      announce(
        t('Moved {name} to {tab}.', {
          name: widgetName(widget),
          tab: props.dashboardTabs.find(({key}) => key === tab)?.name ?? '',
        })
      );
    } catch {
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  /** Remounts a widget whenever its settings, data, or markup change. */
  const widgetKeys = computed(
    () =>
      new Map(
        widgets.value.map((widget) => [
          widget.id,
          JSON.stringify([
            widget.id,
            widget.settings,
            widget.data,
            widget.fragment,
          ]),
        ])
      )
  );
</script>

<template>
  <CpContainer>
    <LayoutSlot name="content-actions">
      <div class="flex gap-2">
        <ActionMenu :actions="actions" :label="t('New widget')"
          ><template #invoker
            ><craft-button
              slot="invoker"
              type="button"
              icon="plus"
              .disabled="busy"
              >{{ t('New widget') }}</craft-button
            ></template
          ></ActionMenu
        >
        <ActionMenu
          :actions="tabActions"
          :label="t('Tab actions')"
          icon="ellipsis"
        />
        <WidgetManager
          v-model:opened="managing"
          :widgets="savedWidgets"
          :tabs="dashboardTabs"
          :widget-tabs="widgetTabs"
          :columns="columns"
          :busy="busy"
          :colors="widgetColors"
          @remove="remove"
          @reorder="reorder"
          @move="move"
          @resize="resize"
          @recolor="recolor"
          @reset="reset"
        />
      </div>
    </LayoutSlot>
    <craft-tabs
      v-if="dashboardTabs.length > 1"
      class="dashboard-tabs"
      :label="t('Dashboard tabs')"
      sync-location-hash="false"
      .selectedIndex="selectedIndex"
      @craft-tab-show="onTabShow"
    >
      <craft-tab
        v-for="tab in dashboardTabs"
        :key="tab.key"
        slot="tab"
        :controls="`dashboard-tab-${tab.key}`"
        >{{ tab.name }}</craft-tab
      >
    </craft-tabs>
    <section
      v-for="tab in dashboardTabs"
      :id="`dashboard-tab-${tab.key}`"
      :key="tab.key"
      :class="{hidden: tab.key !== selectedTab}"
    >
      <template v-if="tab.key === selectedTab">
        <craft-callout v-if="deleted" class="block mb-lg" role="status">
          <span>{{ t('“{name}” deleted.', {name: widgetName(deleted)}) }}</span>
          <craft-button
            slot="action"
            type="button"
            .disabled="busy"
            @click="undo"
            >{{ t('Undo') }}</craft-button
          >
        </craft-callout>
        <craft-empty
          v-if="!widgets.length"
          :label="t('You don’t have any widgets yet.')"
        ></craft-empty>
        <div id="dashboard-grid" ref="container" class="dashboard-grid">
          <Widget
            v-for="widget in widgets"
            :key="widgetKeys.get(widget.id)"
            class="item"
            :data-colspan="widget.colspan"
            :widget="widget"
            :ready="ready"
            @saved="saved(widget.id, $event)"
            @cancel="cancel(widget.id)"
            @resize="refreshGrid"
            @settings="settingsToggled(widget.id, $event)"
          />
        </div>
      </template>
    </section>
  </CpContainer>
</template>

<style scoped>
  .dashboard-tabs {
    margin-block-end: var(--c-spacing-lg);
  }

  /* Its height comes from the widgets placed in it, so it ends at the last
     one's edge. The margin matches the space above the page's header. */
  .dashboard-grid {
    position: relative;
    margin-block-end: var(--c-spacing-lg);
  }
  .item {
    margin-block-end: 14px;
  }

  /* A widget with no color has no fill of its own, like an uncolored element
     card, and, like element cards (see cp.css), it and a white widget still get
     a filled header bar. */
  .dashboard-grid
    :deep(craft-card:not([data-color]):not([active])::part(header)) {
    background-color: var(--c-card-header-fill-neutral);
  }
  .dashboard-grid
    :deep(craft-card[data-color='white']:not([active])::part(header)) {
    background-color: var(--c-card-header-fill-white);
  }

  /* Headers take the body's own inline padding (card.styles.ts's .card-body,
     16px growing to 24px on wide cards; cqi resolves against the same card),
     so a widget's title lines up with its content. */
  .dashboard-grid :deep(craft-card::part(header)) {
    padding-block: var(--c-spacing-md);
    padding-inline: clamp(
      var(--c-spacing-lg),
      2cqi + var(--c-spacing-md),
      calc(var(--c-spacing) * 6)
    );
  }
</style>
