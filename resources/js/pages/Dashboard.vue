<script setup lang="ts">
  import {computed, nextTick, useTemplateRef} from 'vue';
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
  import {
    reorder as reorderWidgets,
    updateColspan,
    updateColor,
  } from '@actions/Dashboard/WidgetsController';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {useMessages} from '@/modules/messages/useMessages';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import Widget from '@/modules/dashboard/Widget.vue';
  import DashboardSettings from '@/modules/dashboard/DashboardSettings.vue';
  import {useDashboard} from '@/modules/dashboard/useDashboard';
  import type {DashboardWidget, WidgetType} from '@/modules/dashboard/types';
  import {widgetName} from '@/modules/dashboard/widgetName';
  import {askTabName} from '@/modules/dashboard/askTabName';

  /** A tab of the user's dashboard. `own` is set for tabs they added. */
  type DashboardTab = {
    key: string;
    name: string;
    own: boolean;
    /** The tab's widgets, without their content. */
    widgets: Omit<
      DashboardWidget,
      'subtitle' | 'component' | 'data' | 'fragment' | 'hasSettings'
    >[];
  };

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
    wasReset,
    actions,
    saved,
    cancel,
    remove,
    undo,
    reorder,
    resize,
    recolor,
    reset,
    undoReset,
    refreshGrid,
    reflow,
    settingsToggled,
    newWidgetTab,
    movesSettled,
    add,
  } = useDashboard(props, {showNewSettings: openWidgetSettings});

  const messages = useMessages();
  const {announce} = useAnnouncer();

  const selectedIndex = computed(() =>
    props.dashboardTabs.findIndex(({key}) => key === props.selectedTab)
  );

  /**
   * Each tab with its widgets, for the settings. The tab shown lists the
   * widgets on screen, which change as they're edited, and each tab ends
   * with any new widget added to it whose settings are being filled in.
   */
  const settingsTabs = computed(() =>
    props.dashboardTabs.map((tab) => {
      const added = widgets.value.filter(
        ({id}) => id < 0 && newWidgetTab(id) === tab.key
      );

      return {
        key: tab.key,
        name: tab.name,
        widgets:
          tab.key === props.selectedTab
            ? [...savedWidgets.value, ...added]
            : [...(tab.widgets as DashboardWidget[]), ...added],
      };
    })
  );

  /** The widgets each tab's New widget menu offers. */
  const newWidgetTypes = computed(() =>
    Object.entries(props.widgetTypes)
      .filter(([, info]) => info.selectable)
      .map(([type, info]) => ({type, label: info.name, iconSvg: info.iconSvg}))
  );

  /**
   * Shows a tab, loading only its widgets. The first tab has the dashboard's
   * own URL; others add `?tab=`, so they can be linked to.
   */
  async function showTab(key: string, reloadTabs = false) {
    // The tabs' widgets are reloaded too, as the tab shown may have changed
    // since they loaded. A new widget's move onto its tab is in them.
    await movesSettled();
    router.get(
      dashboardIndex.url(
        undefined,
        // Which tab is first can change with the reload, so it's named then.
        key === props.dashboardTabs[0]?.key && !reloadTabs
          ? {}
          : {query: {tab: key}}
      ),
      {},
      {
        only: ['widgets', 'selectedTab', 'dashboardTabs'],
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

  async function addTab() {
    const name = await askTabName();
    if (name && (await changeTabs(storeTab.url(), {name}))) {
      announce(t('Added {name}.', {name}));
    }
  }

  function tabByKey(key: string) {
    return settingsTabs.value.find((tab) => tab.key === key)!;
  }

  async function renameTab(key: string) {
    const name = await askTabName(tabByKey(key).name);
    if (name) {
      await changeTabs(renameTabAction.url(), {key, name});
    }
  }

  async function moveTab(from: number, to: number) {
    if (from === to) return;

    const keys = props.dashboardTabs.map(({key}) => key);
    const [key] = keys.splice(from, 1);
    keys.splice(to, 0, key!);
    const name = tabByKey(key!).name;

    if (await changeTabs(reorderTabs.url(), {keys})) {
      announce(
        t('Moved {name} to position {position}', {name, position: to + 1})
      );
    }
  }

  async function removeTab(key: string) {
    const tab = tabByKey(key);
    const count = tab.widgets.length;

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
        {key},
        key === props.selectedTab
          ? props.dashboardTabs.find((other) => other.key !== key)?.key
          : props.selectedTab
      )
    ) {
      announce(t('“{name}” removed.', {name: tab.name}));
    }
  }

  /**
   * Saves a change to a widget on a tab that isn't shown, whose widgets
   * aren't loaded, then reloads the tabs' widget lists.
   */
  async function changeOtherTab(
    url: string,
    data: Record<string, unknown>
  ): Promise<boolean> {
    if (busy.value) return false;

    busy.value = true;

    try {
      await actionClient.post(url, data);
      router.reload({only: ['dashboardTabs']});

      return true;
    } catch {
      messages.error(t('Couldn’t save widget.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  function resizeOn(widget: DashboardWidget, colspan: number, tab: string) {
    if (tab === props.selectedTab) {
      resize(widget, colspan);
    } else {
      changeOtherTab(updateColspan.url(), {id: widget.id, colspan});
    }
  }

  function recolorOn(
    widget: DashboardWidget,
    color: CraftCms.Cms.Shared.Enums.Color | null,
    tab: string
  ) {
    if (tab === props.selectedTab) {
      recolor(widget, color);
    } else {
      changeOtherTab(updateColor.url(), {id: widget.id, color});
    }
  }

  async function reorderOn(tab: string, from: number, to: number) {
    if (tab === props.selectedTab) {
      reorder(from, to);
      return;
    }

    const order = [...tabByKey(tab).widgets];
    const [moved] = order.splice(from, 1);
    order.splice(to, 0, moved!);

    if (
      await changeOtherTab(reorderWidgets.url(), {
        ids: JSON.stringify(order.map(({id}) => id)),
      })
    ) {
      announce(
        t('Moved {name} to position {position}', {
          name: widgetName(moved!),
          position: to + 1,
        })
      );
    }
  }

  /** Moves a widget from one tab to another, at `index` in it if given. */
  async function move(
    widget: DashboardWidget,
    to: string,
    from: string,
    index?: number
  ) {
    if (busy.value || to === from) return;

    busy.value = true;

    try {
      // The tab's widgets, before it's moved there.
      const order = tabByKey(to).widgets.filter(({id}) => id > 0);
      await actionClient.post(moveWidget.url(), {id: widget.id, tab: to});

      if (index !== undefined) {
        order.splice(index, 0, widget);
        await actionClient.post(reorderWidgets.url(), {
          ids: JSON.stringify(order.map(({id}) => id)),
        });
      }

      if (from === props.selectedTab) {
        cancel(widget.id);
        router.reload({only: ['dashboardTabs']});
      } else {
        router.reload({
          only:
            to === props.selectedTab
              ? ['widgets', 'dashboardTabs']
              : ['dashboardTabs'],
        });
      }
      announce(
        t('Moved {name} to {tab}.', {
          name: widgetName(widget),
          tab: tabByKey(to).name,
        })
      );
    } catch {
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  const settingsButton = useTemplateRef<HTMLElement>('settingsButton');
  const settings =
    useTemplateRef<InstanceType<typeof DashboardSettings>>('settings');
  let closing = false;

  function openManager() {
    reflow(() => (managing.value = true));
  }

  const newWidgetButton = useTemplateRef<HTMLElement>('newWidgetButton');

  /**
   * The button to put focus back on when the settings close, if they were
   * opened just for a widget's settings.
   */
  let returnFocus: (() => HTMLElement | null | undefined) | null = null;

  /** A widget's settings button, on its card. */
  function widgetSettingsButton(id: number) {
    return document.querySelector<HTMLElement>(
      `#widget${id} .widget-settings-button`
    );
  }

  /**
   * Opens a widget's settings. If the settings were closed, they open just
   * for it, and close again when it's saved or cancelled.
   */
  async function openWidgetSettings(id: number) {
    // Other settings are being saved. A new widget isn't added without its settings.
    if (settings.value?.saving) {
      if (id < 0) cancel(id);
      return;
    }

    const alone = !managing.value;

    if (alone) {
      returnFocus =
        id < 0 ? () => newWidgetButton.value : () => widgetSettingsButton(id);
      openManager();
    }

    await nextTick();
    settings.value?.openWidget(id, alone);
  }

  /** A widget's settings were saved, on the tab shown or another one. */
  function savedOn(
    widget: DashboardWidget,
    result: DashboardWidget | false,
    tab: string
  ) {
    // A new widget is put on its tab by `saved()`, wherever it is.
    if (widget.id < 0 || tab === props.selectedTab) {
      saved(widget.id, result);

      // A new widget, now on the dashboard, is where focus goes back to.
      if (returnFocus && widget.id < 0 && result && tab === props.selectedTab) {
        returnFocus = () => widgetSettingsButton(result.id);
      }
    } else {
      router.reload({only: ['dashboardTabs']});
    }
  }

  /**
   * Slides the settings out, then closes them, putting focus back on the
   * button that opened them.
   */
  async function closeManager() {
    if (closing || settings.value?.saving) return;

    closing = true;
    const target = returnFocus;
    returnFocus = null;
    (target?.() ?? settingsButton.value)?.focus();

    try {
      const restore = (await settings.value?.leave()) ?? (() => {});
      // A new widget isn't added unless its settings are saved.
      for (const {id} of widgets.value) {
        if (id < 0) cancel(id);
      }
      reflow(() => (managing.value = false));
      await nextTick();
      restore();
      // A saved widget's card is drawn again, with a new settings button.
      target?.()?.focus();
    } finally {
      closing = false;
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
  <div class="dashboard" :class="{'dashboard--managing': managing}">
    <LayoutSlot name="content-actions">
      <div class="flex gap-2">
        <ActionMenu :actions="actions" :label="t('New widget')"
          ><template #invoker
            ><craft-button
              ref="newWidgetButton"
              slot="invoker"
              type="button"
              icon="plus"
              .disabled="busy"
              >{{ t('New widget') }}</craft-button
            ></template
          ></ActionMenu
        >
        <craft-button
          ref="settingsButton"
          type="button"
          icon="gear"
          :aria-label="t('Settings')"
          :aria-expanded="managing"
          :aria-controls="managing ? 'widget-settings' : undefined"
          @click="managing ? closeManager() : openManager()"
        ></craft-button>
      </div>
    </LayoutSlot>
    <div class="dashboard__main">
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
            <span>{{
              t('“{name}” deleted.', {name: widgetName(deleted)})
            }}</span>
            <craft-button
              slot="action"
              type="button"
              .disabled="busy"
              @click="undo"
              >{{ t('Undo') }}</craft-button
            >
          </craft-callout>
          <craft-callout v-else-if="wasReset" class="block mb-lg" role="status">
            <span>{{ t('Dashboard reset.') }}</span>
            <craft-button
              slot="action"
              type="button"
              .disabled="busy"
              @click="undoReset"
              >{{ t('Undo') }}</craft-button
            >
          </craft-callout>
          <craft-empty
            v-if="!savedWidgets.length"
            :label="t('You don’t have any widgets yet.')"
          ></craft-empty>
          <!-- A function ref: in the tabs' v-for, a named one would collect a list. -->
          <div
            id="dashboard-grid"
            :ref="
              (el) => {
                // Switching back to an earlier tab mounts its panel before the
                // later one unmounts, so only the shown tab's panel unsets it.
                if (el || tab.key === selectedTab) {
                  container = (el as HTMLElement) ?? undefined;
                }
              }
            "
            class="dashboard-grid"
          >
            <Widget
              v-for="widget in savedWidgets"
              :key="widgetKeys.get(widget.id)"
              class="item"
              :data-colspan="widget.colspan"
              :widget="widget"
              :ready="ready"
              @resize="refreshGrid"
              @open-settings="openWidgetSettings(widget.id)"
              @close-settings="settings?.closeWidget(widget.id)"
            />
          </div>
        </template>
      </section>
    </div>
    <DashboardSettings
      v-if="managing"
      id="widget-settings"
      ref="settings"
      class="dashboard__settings"
      :anchor="settingsButton"
      :tabs="settingsTabs"
      :selected-tab="selectedTab"
      :columns="columns"
      :busy="busy"
      :colors="widgetColors"
      @close="closeManager"
      @remove="remove"
      @reorder="reorderOn"
      @move="move"
      @resize="resizeOn"
      @recolor="recolorOn"
      @add-tab="addTab"
      @rename-tab="renameTab"
      @remove-tab="removeTab"
      @reorder-tabs="moveTab"
      @reset="reset"
      :widget-types="newWidgetTypes"
      @add-widget="(type, tab) => add(type, tab)"
      @saved="savedOn"
      @cancel="(widget) => widget.id < 0 && cancel(widget.id)"
      @settings-toggled="(widget, open) => settingsToggled(widget.id, open)"
    />
  </div>
</template>

<style scoped>
  /* The content's gutters, then the settings, against the end of the pane,
     which they slide in from. */
  .dashboard {
    display: grid;
    grid-template-columns:
      var(--cp-container-padding) minmax(0, 1fr)
      var(--cp-container-padding);
    overflow-x: clip;
  }

  .dashboard__main {
    grid-area: 1 / 2;
  }

  /* Too narrow for both, the settings cover the widgets, which keep their
     place, so their grid doesn't lay itself out again. */
  .dashboard__settings {
    grid-area: 1 / 1 / auto / -1;
    background-color: var(--c-surface-default);
  }

  .dashboard--managing > .dashboard__main {
    visibility: hidden;
  }

  @container cp-content-view (width >= 695.5px) {
    .dashboard--managing {
      grid-template-columns:
        var(--cp-container-padding) minmax(0, 1fr)
        var(--cp-container-padding) var(--dashboard-settings-width);
    }

    .dashboard__settings {
      grid-area: 1 / 4;
      background-color: transparent;
    }

    .dashboard--managing > .dashboard__main {
      visibility: visible;
    }
  }

  .dashboard-tabs {
    margin-block-end: var(--c-spacing-lg);
  }

  /* The first tab's label and selected indicator start where the rail does,
     its hover fill hanging past it. */
  .dashboard-tabs > craft-tab:first-of-type {
    margin-inline-start: calc(-1 * var(--c-tab-padding-inline));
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

<style>
  /* The dashboard's settings take the place of a widget column, and are
     about as wide as one: the grid's width without them, split into the
     columns it would have had (one per 320px), rounded down to a whole
     number of dots, less a pixel so the outlines in them fall on the dots.
     Beside them, the grid keeps one column fewer, and at most four. The
     title row ends where the grid does, so the button that opens them is
     beside them.

     Container queries can't read custom properties, so the widths each
     column count starts at are worked out from the content's gutters,
     which are 4% of its width, between 16px and 48px. */
  .dashboard,
  #cp-content-header:has(~ .dashboard--managing) {
    --dashboard-grid-width: calc(100cqi - 2 * var(--cp-container-padding));
  }

  @container cp-content-view (width >= 695.5px) {
    .dashboard,
    #cp-content-header:has(~ .dashboard--managing) {
      --dashboard-settings-width: calc(
        round(down, var(--dashboard-grid-width) / 2, var(--c-spacing-lg)) - 1px
      );
    }

    #cp-content-header:has(~ .dashboard--managing) {
      padding-inline-end: var(--dashboard-settings-width);
    }
  }

  @container cp-content-view (width >= 1043.5px) {
    .dashboard,
    #cp-content-header:has(~ .dashboard--managing) {
      --dashboard-settings-width: calc(
        round(down, var(--dashboard-grid-width) / 3, var(--c-spacing-lg)) - 1px
      );
    }
  }

  @container cp-content-view (width >= 1376px) {
    .dashboard,
    #cp-content-header:has(~ .dashboard--managing) {
      --dashboard-settings-width: calc(
        round(down, var(--dashboard-grid-width) / 4, var(--c-spacing-lg)) - 1px
      );
    }
  }

  @container cp-content-view (width >= 1696px) {
    .dashboard,
    #cp-content-header:has(~ .dashboard--managing) {
      --dashboard-settings-width: calc(
        round(down, var(--dashboard-grid-width) / 5, var(--c-spacing-lg)) - 1px
      );
    }
  }
</style>
