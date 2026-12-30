<script setup lang="ts">
  import {computed, nextTick, shallowRef, useTemplateRef, watch} from 'vue';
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
  import ScreenPanel from '@/common/components/ScreenPanel.vue';
  import {useScreenPanels} from '@/common/composables/screenPanels';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import Widget from '@/modules/dashboard/Widget.vue';
  import DashboardSettings from '@/modules/dashboard/DashboardSettings.vue';
  import WidgetSettings from '@/modules/dashboard/WidgetSettings.vue';
  import {openWidgetSettings as openWidgetSettingsSlideout} from '@/modules/dashboard/widgetSettingsSlideout';
  import {closeSlideout, setSlideoutBusy} from '@/common/slideouts';
  import {reloaded, useDashboard} from '@/modules/dashboard/useDashboard';
  import type {DashboardWidget, WidgetType} from '@/modules/dashboard/types';
  import {widgetName} from '@/modules/dashboard/widgetName';
  import {askTabName, confirmTabRemoval} from '@/modules/dashboard/tabDialogs';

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
    /** Whether the dashboard differs from the one the user inherits. */
    customized: boolean;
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
    customized,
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
   * own URL; others add `?tab=`, so they can be linked to. Resolves once the
   * visit has finished, with whether they loaded: a failed or canceled visit
   * leaves the page as it was.
   */
  async function showTab(key: string, reloadTabs = false): Promise<boolean> {
    // The tabs' widgets are reloaded too, as the tab shown may have changed
    // since they loaded. A new widget's move onto its tab is in them.
    await movesSettled();
    let loaded = false;
    return new Promise<boolean>((resolve) =>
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
          onSuccess: () => {
            loaded = true;
          },
          onFinish: () => resolve(loaded),
        }
      )
    );
  }

  function onTabShow(event: Event) {
    const index = (event.target as HTMLElement & {selectedIndex: number})
      .selectedIndex;
    const key = props.dashboardTabs[index]?.key;
    if (key && key !== props.selectedTab) showTab(key);
  }

  /**
   * Posts a tab change, then reloads the tabs and the tab shown. Resolves
   * with whether it was saved and is on the page; a change whose reload
   * fails is still saved, but resolves `false`.
   */
  async function changeTabs(
    url: string,
    data: Record<string, unknown>,
    show?: string
  ): Promise<boolean> {
    if (busy.value) return false;

    busy.value = true;

    try {
      const response = await actionClient.post(url, data);

      return await showTab(
        show ?? response.data?.key ?? props.selectedTab,
        true
      );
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

    if (count && !(await confirmTabRemoval(tab.name, count))) {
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
      void settingsPanel.value?.restoreFocus();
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

  /**
   * Moves a widget from one tab to another, at `index` in it if given.
   * Resolves once the tabs show it there, with whether it was moved and they
   * do; a move whose reload fails is still saved, but resolves `false`.
   */
  async function move(
    widget: DashboardWidget,
    to: string,
    from: string,
    index?: number
  ) {
    if (busy.value || to === from) return false;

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

      if (from === props.selectedTab) cancel(widget.id);
      const shown = await reloaded({
        only:
          from !== props.selectedTab && to === props.selectedTab
            ? ['widgets', 'dashboardTabs']
            : ['dashboardTabs'],
      });
      // Saved, but the tabs haven't changed, so there's nothing to focus.
      if (!shown) return false;

      announce(
        t('Moved {name} to {tab}.', {
          name: widgetName(widget),
          tab: tabByKey(to).name,
        })
      );

      return true;
    } catch {
      messages.error(t('Couldn’t save widget.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  const settingsButton = useTemplateRef<HTMLElement>('settingsButton');
  const settingsPanel =
    useTemplateRef<InstanceType<typeof DashboardSettings>>('settingsPanel');

  /** Removes a widget from the settings, then focuses what they chose. */
  async function removeFromSettings(widget: DashboardWidget, tab: string) {
    if (await remove(widget, tab)) void settingsPanel.value?.restoreFocus();
  }

  /** Moves a widget from the settings, then focuses it in its new tab. */
  async function moveFromSettings(
    widget: DashboardWidget,
    to: string,
    from: string,
    index?: number
  ) {
    if (await move(widget, to, from, index)) {
      void settingsPanel.value?.restoreFocus();
    }
  }

  /** The settings are a details panel, opened from the gear button. */
  const SETTINGS_PANEL = 'dashboard-settings';
  /** The details column's element for it, which the gear button controls. */
  const SETTINGS_PANEL_ELEMENT = `details-panel-${SETTINGS_PANEL}-panel`;
  const screenPanels = useScreenPanels();
  const settingsOpen = computed(
    () => screenPanels?.openPanelId.value === SETTINGS_PANEL
  );
  /** Whether they're open, and not on their way out, as the gear button shows. */
  const settingsShown = computed(
    () =>
      settingsOpen.value &&
      screenPanels?.closingPanelId.value !== SETTINGS_PANEL
  );

  function openManager(withFocus = true) {
    reflow(() => {
      managing.value = true;
      screenPanels?.open(SETTINGS_PANEL, {withFocus});
    });
  }

  /** A widget's settings button, on its card. */
  function widgetSettingsButton(id: number) {
    return document.querySelector<HTMLElement>(
      `#widget${id} .widget-settings-button`
    );
  }

  /** The button that opens a widget's menu in the settings. */
  function widgetActionsButton(id: number) {
    return document.querySelector<HTMLElement>(
      `[data-widget-actions="${id}"] [slot="invoker"]`
    );
  }

  /** The widget whose settings are open in a slideout, and its tab. */
  const editing = shallowRef<{widget: DashboardWidget; tab: string} | null>(
    null
  );
  /**
   * The slideout's body, which the settings are teleported into, and the
   * widget they're for. They stay until the slideout has slid away.
   */
  const slideoutBody = shallowRef<HTMLElement | null>(null);
  const shown = shallowRef<DashboardWidget | null>(null);
  const widgetForm =
    useTemplateRef<InstanceType<typeof WidgetSettings>>('widgetForm');
  /** The settings as last changed, for the slideout's unsaved-changes prompt. */
  const editedSettings = shallowRef('');
  let editingPanel: string | null = null;
  let savedWidget: DashboardWidget | false | null = null;
  /** Whether the settings are saving, during which they stay open. */
  let saving = false;

  /** Opens a widget's settings by its ID, wherever it is. */
  function openWidgetSettings(id: number) {
    for (const tab of settingsTabs.value) {
      const widget = tab.widgets.find((widget) => widget.id === id);

      if (widget) {
        void editWidget(widget, tab.key);
        return;
      }
    }
  }

  async function editWidget(widget: DashboardWidget, tab: string) {
    // A new widget isn't added without its settings.
    if (editing.value) {
      if (widget.id < 0) cancel(widget.id);
      return;
    }

    editing.value = {widget, tab};
    editedSettings.value = '';
    savedWidget = null;
    saving = false;
    let body: HTMLElement | null = null;

    const panel = await openWidgetSettingsSlideout({
      title: () => (editing.value ? widgetName(editing.value.widget) : ''),
      settings: () => editedSettings.value,
      mount: (target) => {
        if (target) {
          body = target;
          slideoutBody.value = target;
          shown.value = widget;
        } else if (slideoutBody.value === body) {
          // Unless another widget's settings have opened since.
          slideoutBody.value = null;
          shown.value = null;
        }
      },
      save: () => widgetForm.value?.save(),
      // A saved widget is drawn again, so focus goes to its new button.
      returnFocus: () =>
        savedWidget
          ? managing.value
            ? widgetActionsButton(savedWidget.id)
            : widgetSettingsButton(savedWidget.id)
          : null,
      onClosed: () => {
        const current = editing.value;
        editing.value = null;
        editingPanel = null;

        if (current && current.widget.id < 0 && savedWidget === null) {
          cancel(current.widget.id);
        }
      },
    });

    if (panel) {
      editingPanel = panel.id;
    } else {
      editing.value = null;
      if (widget.id < 0) cancel(widget.id);
    }
  }

  function closeWidgetSettings() {
    if (editingPanel && !saving) closeSlideout(editingPanel, {force: true});
  }

  function widgetProcessing(processing: boolean) {
    saving = processing;
    if (editingPanel) setSlideoutBusy(editingPanel, processing);
  }

  function widgetSaved(result: DashboardWidget | false) {
    const current = editing.value;
    if (!current) return;

    savedWidget = result || current.widget;
    saving = false;
    savedOn(current.widget, result, current.tab);
    if (editingPanel) closeSlideout(editingPanel, {force: true});
  }

  /** The widget whose settings form is showing, to say when it goes. */
  let formWidget: DashboardWidget | null = null;

  function formToggled(open: boolean) {
    if (open) formWidget = shown.value;
    if (formWidget) settingsToggled(formWidget.id, open);
    if (!open) formWidget = null;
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
    } else {
      router.reload({only: ['dashboardTabs']});
    }
  }

  function closeManager() {
    screenPanels?.close(SETTINGS_PANEL, {returnFocus: false});
  }

  // The panel can close from its own header, Escape, or the shell, and open
  // from the URL hash, so `managing` follows it.
  watch(settingsOpen, async (open) => {
    if (open) {
      managing.value = true;
      return;
    }

    if (!managing.value) return;

    // Focus was in the panel, which is hidden now.
    const lost =
      document.activeElement === document.body ||
      !!document
        .getElementById(SETTINGS_PANEL_ELEMENT)
        ?.contains(document.activeElement);

    // A new widget isn't added unless its settings are saved.
    for (const {id} of widgets.value) {
      if (id < 0) cancel(id);
    }
    reflow(() => (managing.value = false));

    if (lost) {
      await nextTick();
      settingsButton.value?.focus();
    }
  });

  // Reset closes them, and the dashboard can be asked to open them.
  watch(managing, (value) => {
    if (value && !settingsOpen.value) {
      screenPanels?.open(SETTINGS_PANEL);
    } else if (!value && settingsOpen.value) {
      closeManager();
    }
  });

  const RESET_MESSAGE = 'dashboard-reset-message';

  // Reset closes the settings that had focus, so focus goes to the message
  // saying it happened, with its Undo next. Once the message goes, by Undo or
  // Dismiss, focus goes back to the Settings button the reset was made from.
  async function resetDashboard() {
    if (await reset()) {
      await nextTick();
      document.getElementById(RESET_MESSAGE)?.focus();
    }
  }

  async function undoDashboardReset() {
    if (await undoReset()) {
      await nextTick();
      settingsButton.value?.focus();
    }
  }

  async function dismissReset() {
    wasReset.value = false;
    await nextTick();
    settingsButton.value?.focus();
  }

  /** The widget whose row in the settings is hovered. */
  const highlightedId = shallowRef<number | null>(null);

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
  <div class="dashboard">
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
        <craft-button
          ref="settingsButton"
          type="button"
          icon="gear"
          :aria-label="t('Settings')"
          :aria-expanded="settingsShown"
          .active="settingsShown"
          :aria-controls="SETTINGS_PANEL_ELEMENT"
          @click="settingsShown ? closeManager() : openManager()"
        ></craft-button>
      </div>
    </LayoutSlot>
    <div>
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
              size="small"
              .disabled="busy"
              @click="undo"
              >{{ t('Undo') }}</craft-button
            >
          </craft-callout>
          <craft-callout v-else-if="wasReset" class="block mb-lg" role="status">
            <span :id="RESET_MESSAGE" tabindex="-1">{{
              t('Dashboard reset.')
            }}</span>
            <craft-button
              slot="action"
              type="button"
              size="small"
              inherit
              .disabled="busy"
              @click="undoDashboardReset"
              >{{ t('Undo') }}</craft-button
            >
            <craft-button
              slot="dismiss"
              type="button"
              variant="plain"
              inherit
              size="small"
              icon="xmark"
              :aria-label="t('Dismiss')"
              @click="dismissReset"
            ></craft-button>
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
              :highlighted="highlightedId === widget.id"
              @resize="refreshGrid"
              @open-settings="openWidgetSettings(widget.id)"
              @close-settings="
                editing?.widget.id === widget.id && closeWidgetSettings()
              "
            />
          </div>
        </template>
      </section>
    </div>
    <ScreenPanel
      :id="SETTINGS_PANEL"
      :label="t('Dashboard Settings')"
      icon="gear"
      without-trigger
    >
      <DashboardSettings
        v-if="managing"
        ref="settingsPanel"
        in-panel
        :resettable="customized"
        :tabs="settingsTabs"
        :selected-tab="selectedTab"
        :columns="columns"
        :busy="busy"
        :colors="widgetColors"
        @remove="removeFromSettings"
        @reorder="reorderOn"
        @move="moveFromSettings"
        @resize="resizeOn"
        @recolor="recolorOn"
        @add-tab="addTab"
        @rename-tab="renameTab"
        @remove-tab="removeTab"
        @reorder-tabs="moveTab"
        @reset="resetDashboard"
        :widget-types="newWidgetTypes"
        @add-widget="(type, tab) => add(type, tab)"
        :edit-widget="editWidget"
        @highlight="(widget) => (highlightedId = widget?.id ?? null)"
      />
    </ScreenPanel>
    <Teleport v-if="shown && slideoutBody" :to="slideoutBody">
      <WidgetSettings
        ref="widgetForm"
        :key="shown.id"
        :widget="shown"
        autofocus
        hide-actions
        @saved="widgetSaved"
        @cancel="closeWidgetSettings"
        @processing="widgetProcessing"
        @change="editedSettings = widgetForm?.values() ?? ''"
        @vue:mounted="formToggled(true)"
        @vue:before-unmount="formToggled(false)"
      />
    </Teleport>
  </div>
</template>

<style scoped>
  .dashboard {
    padding-inline: var(--cp-container-padding);
  }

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
