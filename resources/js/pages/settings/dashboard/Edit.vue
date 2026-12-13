<script setup lang="ts">
  import {
    computed,
    nextTick,
    onMounted,
    onUnmounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
  } from 'vue';
  import {ButtonVariant, actionClient, t} from '@craftcms/ui';
  import {router, useForm} from '@inertiajs/vue3';
  import CreateActionButton from '@/modules/admin-table/components/CreateActionButton.vue';
  import AdminTableNode from '@/modules/ui/AdminTableNode.vue';
  import type {TableNodePayload} from '@/modules/ui/table-types';
  import type {UiPayload} from '@/modules/ui/types';
  import CpContainer from '@/common/components/CpContainer.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import {Grid} from '@/modules/grid/grid';
  import {useMessages} from '@/modules/messages/useMessages';
  import {useSettingsSave} from '@/modules/settings/composables/useSettingsSave';
  import Widget from '@/modules/dashboard/Widget.vue';
  import DashboardSettings from '@/modules/dashboard/DashboardSettings.vue';
  import {provideHtmlWidgets} from '@/modules/dashboard/htmlWidgets';
  import {loadSettingsUi} from '@/modules/dashboard/settingsUi';
  import type {
    DashboardWidget,
    WidgetPreview,
    WidgetType,
  } from '@/modules/dashboard/types';
  import {widgetName} from '@/modules/dashboard/widgetName';
  import {askTabName} from '@/modules/dashboard/askTabName';
  import {
    confirmInDialog,
    confirmTabRemoval,
  } from '@/modules/dashboard/confirmInDialog';

  /**
   * A widget in the builder. Customizations know widgets by their keys; the
   * widget's ID only tells them apart on the page, and is negative while a
   * new widget's settings are first being filled in.
   */
  type BuilderWidget = {
    key: string;
    hidden: boolean;
    /** The dashboard tab it's on. */
    tab: string;
    /** Whether the dashboard's users can't have it, so it isn't rendered. */
    unavailable: boolean;
    widget: DashboardWidget;
  };

  type BuilderTab = {key: string; name: string; hidden: boolean};

  /** The tab every dashboard has, which can't be removed. */
  const MAIN_TAB = 'main';

  const props = defineProps<{
    isDefault: boolean;
    /** The user group whose dashboard this is. */
    groupName?: string | null;
    groupUid?: string | null;
    /** Whether user groups can have their own dashboards, and any exist. */
    hasUserGroups: boolean;
    widgets: BuilderWidget[];
    /** The widgets the dashboard inherits, with nothing customized here, for resetting to. */
    defaultWidgets: BuilderWidget[];
    /** The dashboard's tabs, in order, hidden ones included. */
    dashboardTabs: BuilderTab[];
    /** The tabs the dashboard inherits, for resetting to. */
    defaultDashboardTabs: BuilderTab[];
    widgetTypes: Record<string, {info: WidgetType; single: boolean}>;
    widgetColors: CraftCms.Cms.Shared.Enums.Color[];
    readOnly: boolean;
    saveUrl: string;
    previewUrl: string;
    /**
     * The user group dashboards, for a tab beside the default dashboard's
     * builder. Only the default dashboard has it, on editions with group
     * dashboards.
     */
    groupsTable?: UiPayload | null;
  }>();

  const groupsTableNode = computed(
    () => (props.groupsTable?.nodes[0] as TableNodePayload | undefined) ?? null
  );

  /**
   * The table without its create menu, which is shown below it instead, as
   * on the CP Navigation page.
   */
  const groupsTableWithoutCreate = computed((): TableNodePayload | null =>
    groupsTableNode.value
      ? {
          ...groupsTableNode.value,
          props: {
            ...groupsTableNode.value.props,
            createLabel: null,
            createUrl: null,
            createMenuItems: null,
          },
        }
      : null
  );

  /**
   * Whether the User Groups tab is showing, which has nothing to save, so the
   * builder's Save and Reset buttons are left out of the footer.
   */
  const showingGroups = ref(
    Boolean(props.groupsTable) && window.location.hash === '#dashboard-groups'
  );

  function onTabShow(event: Event): void {
    showingGroups.value =
      (event.target as HTMLElement & {selectedIndex: number}).selectedIndex ===
      1;
  }

  function refreshGroupsTable(): void {
    router.reload({only: ['groupsTable']});
  }

  const messages = useMessages();
  const {announce} = useAnnouncer();

  provideHtmlWidgets();

  /** The builder's widgets, as it shows them. */
  const items = shallowRef<BuilderWidget[]>(props.widgets);

  /** The builder's tabs, as it shows them. */
  const tabs = shallowRef<BuilderTab[]>(props.dashboardTabs);
  const visibleTabs = computed(() => tabs.value.filter(({hidden}) => !hidden));
  const removedTabs = computed(() => tabs.value.filter(({hidden}) => hidden));
  const selectedTab = ref(MAIN_TAB);
  const selectedTabInfo = computed(() =>
    visibleTabs.value.find(({key}) => key === selectedTab.value)!
  );
  const selectedTabIndex = computed(() =>
    visibleTabs.value.indexOf(selectedTabInfo.value)
  );

  /** The tab a widget is on. One whose tab is hidden goes with it. */
  function tabOf(item: BuilderWidget): string {
    return tabs.value.some(({key}) => key === item.tab) ? item.tab : MAIN_TAB;
  }

  type PostedWidget = {
    key: string;
    hidden: boolean;
    tab: string;
    type: string;
    settings: DashboardWidget['settings'];
    colspan: number;
    color: string | null;
  };

  /** What the builder saves, leaving out new widgets still being set up. */
  function posted(widgets: BuilderWidget[]): PostedWidget[] {
    return widgets
      .filter(({widget}) => widget.id > 0)
      .map(({key, hidden, tab, widget}) => ({
        key,
        hidden,
        tab,
        type: widget.type,
        settings: widget.settings,
        colspan: widget.colspan,
        color: widget.color,
      }));
  }

  // Kept as JSON, which the form compares to tell whether there are unsaved
  // changes; Inertia's form types can't describe widget settings.
  const form = useForm({
    widgets: JSON.stringify(posted(props.widgets)),
    tabs: JSON.stringify(props.dashboardTabs),
  });
  watch(items, (value) => {
    form.widgets = JSON.stringify(posted(value));
  });
  watch(tabs, (value) => {
    form.tabs = JSON.stringify(value);
  });

  const {save} = useSettingsSave(
    form,
    () => ({url: props.saveUrl, method: 'put'}),
    {
      transform: () => ({widgets: posted(items.value), tabs: tabs.value}),
      // The User Groups tab has nothing of its own to save.
      keyboardShortcutEnabled: () => !showingGroups.value,
    }
  );

  const isCustomized = computed(
    () =>
      form.widgets !== JSON.stringify(posted(props.defaultWidgets)) ||
      form.tabs !== JSON.stringify(props.defaultDashboardTabs)
  );

  useAppLayout(() => ({
    form,
    hideFooter: showingGroups.value,
    onSave: save,
    // Kept when there's nothing to reset, so it never vanishes while focused.
    formAdditionalButtons: props.readOnly
      ? []
      : [
          {
            label: t('Reset'),
            variant: ButtonVariant.Plain,
            disabled: !isCustomized.value,
            disabledReason: isCustomized.value
              ? null
              : t('Nothing has been customized.'),
            onClick: reset,
          },
        ],
  }));

  /** The selected tab's widgets, without new ones whose settings are being filled in. */
  const shown = computed(() =>
    items.value
      .filter(
        (item) =>
          !item.hidden &&
          tabOf(item) === selectedTab.value &&
          item.widget.id > 0
      )
      .map(({widget}) => widget)
  );
  const removed = computed(() => items.value.filter(({hidden}) => hidden));

  /**
   * Removed widgets, for a group dashboard's New widget menus: each one in
   * its own tab's, or the first tab's if that tab isn't shown. The default
   * dashboard leaves them out, since resetting it brings them back.
   */
  const removedWidgets = computed(() =>
    props.isDefault
      ? []
      : removed.value.map((item) => ({
          key: item.key,
          label: widgetName(item.widget),
          tab: visibleTabs.value.some(({key}) => key === item.tab)
            ? item.tab
            : MAIN_TAB,
        }))
  );
  /** Each visible tab's widgets, for the settings. */
  const settingsTabs = computed(() =>
    visibleTabs.value.map(({key, name}) => ({
      key,
      name,
      widgets: items.value
        .filter((item) => !item.hidden && tabOf(item) === key)
        .map(({widget}) => widget),
    }))
  );

  const settings =
    useTemplateRef<InstanceType<typeof DashboardSettings>>('settings');
  /** The widget whose row in the settings is hovered. */
  const highlightedId = shallowRef<number | null>(null);

  const busy = ref(false);
  const ready = ref(false);
  const columns = ref(4);
  const container = ref<HTMLElement>();
  let grid: Grid | undefined;
  let nextId = Math.max(0, ...props.widgets.map(({widget}) => widget.id)) + 1;
  let nextNewId = -1;

  function createGrid() {
    grid = new Grid(container.value!, {
      maxCols: 4,
      onRefreshCols: () => {
        columns.value = grid?.totalCols ?? 4;
      },
    });
  }

  onMounted(async () => {
    createGrid();
    ready.value = true;
    await nextTick();
    refreshGrid();
  });

  // Each tab's panel has a grid of its own, rendered only while it's shown.
  watch(selectedTab, async () => {
    grid?.destroy();
    await nextTick();
    createGrid();
    refreshGrid();
  });

  onUnmounted(() => {
    ready.value = false;
    grid?.destroy();
  });

  watch(items, async () => {
    await nextTick();
    refreshGrid();
  });

  function refreshGrid() {
    if (!grid?.container) return;

    grid.setItems(
      Array.from(container.value!.children).filter((child) =>
        child.matches('.item')
      )
    );
    grid.refreshCols(true);
    if (!grid.items.length) grid.container.style.height = 'auto';
  }

  function itemFor(widget: DashboardWidget): BuilderWidget {
    return items.value.find((item) => item.widget.id === widget.id)!;
  }

  /** Where a widget's settings are sent to render it, unsaved. */
  function preview(item: BuilderWidget): WidgetPreview {
    return {
      url: props.previewUrl,
      forProjectConfig: true,
      params: {
        id: item.widget.id > 0 ? item.widget.id : nextId,
        groupUid: props.groupUid,
        key: item.key,
        colspan: item.widget.colspan,
        color: item.widget.color,
      },
    };
  }

  function saved(id: number, widget: DashboardWidget | false) {
    if (!widget) return;
    if (widget.id >= nextId) nextId = widget.id + 1;

    items.value = items.value.map((item) =>
      item.widget.id === id ? {...item, widget} : item
    );
  }

  function cancel(id: number) {
    items.value = items.value.filter((item) => item.widget.id !== id);
  }

  /** The widgets each tab's New widget menu offers. */
  const newWidgetTypes = computed(() =>
    Object.entries(props.widgetTypes)
      .filter(
        ([type, {single}]) =>
          !single || !items.value.some(({widget}) => widget.type === type)
      )
      .map(([type, {info}]) => ({
        type,
        label: info.name,
        iconSvg: info.iconSvg,
      }))
  );

  /** A key for a widget the builder adds. */
  function newKey(): string {
    return `w-${Math.random().toString(36).slice(2, 10)}`;
  }

  /** Adds a widget to a tab, the one shown unless given another. */
  async function add(type: string, tab: string = selectedTab.value) {
    if (busy.value) return;

    const info = props.widgetTypes[type]!.info;
    const key = newKey();
    busy.value = true;

    try {
      if (info.hasSettings) {
        // Its settings are shown, and it's rendered once they're filled in.
        const id = nextNewId--;
        const settingsUi = await loadSettingsUi(
          {type, forProjectConfig: true},
          `newwidget${-id}-settings`
        );
        items.value = [
          ...items.value,
          {
            key,
            hidden: false,
            unavailable: false,
            tab,
            widget: {
              id,
              type,
              name: info.name,
              title: info.name,
              subtitle: null,
              colspan: 1,
              maxColspan: info.maxColspan ?? 4,
              color: 'gray',
              settings: {},
              hasSettings: true,
              settingsUi,
              component: null,
              data: null,
              fragment: {html: '', headHtml: '', bodyHtml: ''},
            },
          },
        ];
        await nextTick();
        settings.value?.openWidget(id);
        return;
      }

      const {data} = await actionClient.post(props.previewUrl, {
        id: nextId++,
        groupUid: props.groupUid,
        key,
        type,
        colspan: 1,
        color: 'gray',
      });
      items.value = [
        ...items.value,
        {
          key,
          hidden: false,
          unavailable: false,
          tab,
          widget: data.info,
        },
      ];
      announce(t('Added {name}.', {name: info.name}));
    } catch {
      messages.error(t('Couldn’t add widget.'));
    } finally {
      busy.value = false;
    }
  }

  /**
   * A widget the builder added goes away. An inherited one is hidden, so it
   * stays removed when Craft's default widgets change, and can be restored.
   */
  function remove(widget: DashboardWidget) {
    const item = itemFor(widget);
    // Widgets added on the Default dashboard have builder keys too, but a group's dashboard inherits them.
    const inherited = props.defaultWidgets.some(({key}) => key === item.key);

    items.value = !inherited
      ? items.value.filter((current) => current !== item)
      : items.value.map((current) =>
          current === item ? {...current, hidden: true} : current
        );
    announce(t('“{name}” removed.', {name: widgetName(widget)}));
  }

  /** Brings back a removed inherited widget, on the tab it's restored to. */
  function restore(item: BuilderWidget, tab = tabOf(item)) {
    items.value = items.value.map((current) =>
      current === item ? {...current, hidden: false, tab} : current
    );
    announce(t('“{name}” restored.', {name: widgetName(item.widget)}));
  }

  function reorder(tab: string, from: number, to: number) {
    const order = [...settingsTabs.value.find(({key}) => key === tab)!.widgets];
    order.splice(to, 0, order.splice(from, 1)[0]!);
    const moved = order.map(itemFor);
    items.value = [
      ...moved,
      ...items.value.filter((item) => !moved.includes(item)),
    ];
    announce(
      t('Moved {name} to position {position}', {
        name: widgetName(order[to]!),
        position: to + 1,
      })
    );
  }

  function update(widget: DashboardWidget, changes: Partial<DashboardWidget>) {
    items.value = items.value.map((item) =>
      item.widget.id === widget.id
        ? {...item, widget: {...item.widget, ...changes}}
        : item
    );
  }

  /** Moves a widget to another tab, at `index` in it if given. */
  function move(
    widget: DashboardWidget,
    tab: string,
    _from?: string,
    index?: number
  ) {
    const target = settingsTabs.value.find(({key}) => key === tab)!.widgets;
    const moved = {...itemFor(widget), tab};
    const rest = items.value.filter((item) => item.widget.id !== widget.id);
    // Before the widget now at `index`, or after the tab's last one.
    const before = index === undefined ? undefined : target[index];
    const after = index === undefined ? undefined : target.at(-1);
    const at = before
      ? rest.indexOf(itemFor(before))
      : after
        ? rest.indexOf(itemFor(after)) + 1
        : -1;

    items.value =
      at === -1
        ? items.value.map((item) =>
            item.widget.id === widget.id ? moved : item
          )
        : [...rest.slice(0, at), moved, ...rest.slice(at)];
    announce(
      t('Moved {name} to {tab}.', {
        name: widgetName(widget),
        tab: tabs.value.find(({key}) => key === tab)?.name ?? '',
      })
    );
  }

  function selectTab(event: Event) {
    const index = (event.target as HTMLElement & {selectedIndex: number})
      .selectedIndex;
    selectedTab.value = visibleTabs.value[index]?.key ?? MAIN_TAB;
  }

  async function addTab() {
    const name = await askTabName();
    if (!name) return;

    const key = `t-${Math.random().toString(36).slice(2, 10)}`;
    tabs.value = [...tabs.value, {key, name, hidden: false}];
    selectedTab.value = key;
    announce(t('Added {name}.', {name}));
  }

  function tabInfo(key: string): BuilderTab {
    return visibleTabs.value.find((tab) => tab.key === key)!;
  }

  async function renameTab(key: string) {
    const tab = tabInfo(key);
    const name = await askTabName(tab.name);
    if (!name) return;

    tabs.value = tabs.value.map((current) =>
      current === tab ? {...current, name} : current
    );
  }

  /** Moves a tab among the visible tabs. */
  function moveTab(from: number, to: number) {
    const order = [...visibleTabs.value];
    order.splice(to, 0, order.splice(from, 1)[0]!);
    tabs.value = [...order, ...removedTabs.value];
    announce(
      t('Moved {name} to position {position}', {
        name: order[to]!.name,
        position: to + 1,
      })
    );
  }

  /**
   * A tab the builder added goes away, with the widgets it added to it, and
   * inherited widgets moved onto it go back to their inherited tab. An
   * inherited tab is hidden, with its widgets, so it can be restored.
   */
  async function removeTab(key: string) {
    const tab = tabInfo(key);
    const count =
      settingsTabs.value.find((current) => current.key === key)?.widgets
        .length ?? 0;

    if (count && !(await confirmTabRemoval(tab.name, count))) {
      return;
    }

    if (props.defaultDashboardTabs.some(({key}) => key === tab.key)) {
      tabs.value = tabs.value.map((current) =>
        current === tab ? {...current, hidden: true} : current
      );
    } else {
      const inherited = new Map(
        props.defaultWidgets.map((item) => [item.key, item.tab])
      );
      tabs.value = tabs.value.filter((current) => current !== tab);
      items.value = items.value
        .filter((item) => item.tab !== tab.key || inherited.has(item.key))
        .map((item) =>
          item.tab === tab.key
            ? {...item, tab: inherited.get(item.key) ?? MAIN_TAB}
            : item
        );
    }

    if (selectedTab.value === key) selectedTab.value = MAIN_TAB;
    announce(t('“{name}” removed.', {name: tab.name}));
  }

  function restoreTab(tab: BuilderTab) {
    tabs.value = tabs.value.map((current) =>
      current === tab ? {...current, hidden: false} : current
    );
    announce(t('“{name}” restored.', {name: tab.name}));
  }

  /** Only resets the builder; nothing changes until the dashboard is saved. */
  async function reset(): Promise<void> {
    if (
      form.isDirty &&
      !(await confirmInDialog({
        label: t('Reset to defaults'),
        message: t('Reset the dashboard? Your unsaved changes will be lost.'),
        confirmLabel: t('Reset'),
      }))
    ) {
      return;
    }

    items.value = props.defaultWidgets;
    tabs.value = props.defaultDashboardTabs;
    selectedTab.value = MAIN_TAB;
    announce(t('Dashboard reset. Save to keep it.'));
  }

  /** Remounts a widget whenever its settings, data, or markup change. */
  const widgetKeys = computed(
    () =>
      new Map(
        shown.value.map((widget) => [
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
  <div>
    <LayoutSlot v-if="groupsTableNode" name="content-tabs">
      <craft-tabs
        class="dashboard-page-tabs"
        :label="t('Dashboard')"
        @craft-tab-show="onTabShow"
      >
        <craft-tab slot="tab" controls="dashboard-default">{{
          t('Default')
        }}</craft-tab>
        <craft-tab slot="tab" controls="dashboard-groups">{{
          t('User Groups')
        }}</craft-tab>
      </craft-tabs>
    </LayoutSlot>

    <CpContainer>
      <section id="dashboard-default" class="dashboard-default">
        <p class="dashboard-default__intro max-w-prose">
          {{
            !isDefault
              ? t('Dashboard overrides for the “{group}” user group.', {
                  group: groupName ?? '',
                })
              : hasUserGroups
                ? t(
                    'The default dashboard everyone gets. User group dashboards and individual users’ dashboards build on it.'
                  )
                : t(
                    'The default dashboard everyone gets. Individual users’ dashboards build on it.'
                  )
          }}
        </p>

        <div class="dashboard-default__workspace">
          <div class="dashboard-default__main">
            <div class="dashboard-pane">
              <!-- The dashboard's own tabs. -->
              <craft-tabs
                v-if="visibleTabs.length > 1"
                class="dashboard-tabs"
                :label="t('Dashboard tabs')"
                sync-location-hash="false"
                .selectedIndex="selectedTabIndex"
                @craft-tab-show="selectTab"
              >
                <craft-tab
                  v-for="tab in visibleTabs"
                  :key="tab.key"
                  slot="tab"
                  :controls="`dashboard-tab-${tab.key}`"
                  >{{ tab.name }}</craft-tab
                >
              </craft-tabs>
              <section
                v-for="tab in visibleTabs"
                :id="`dashboard-tab-${tab.key}`"
                :key="tab.key"
                :class="{hidden: tab.key !== selectedTab}"
              >
                <template v-if="tab.key === selectedTab">
                  <craft-empty
                    v-if="!shown.length"
                    :label="t('The dashboard has no widgets.')"
                  ></craft-empty>
                  <!-- A function ref: in the tabs' v-for, a named one would collect a list. -->
                  <div
                    :ref="
                      (el) => {
                        // As on the dashboard, only the shown tab's panel
                        // unsets it.
                        if (el || tab.key === selectedTab) {
                          container = (el as HTMLElement) ?? undefined;
                        }
                      }
                    "
                    class="dashboard-grid"
                  >
                    <template
                      v-for="widget in shown"
                      :key="widgetKeys.get(widget.id)"
                    >
                      <Widget
                        v-if="widget.component && !itemFor(widget).unavailable"
                        class="item"
                        :data-colspan="widget.colspan"
                        :widget="widget"
                        :ready="ready"
                        :highlighted="highlightedId === widget.id"
                        @resize="refreshGrid"
                        @open-settings="settings?.openWidget(widget.id)"
                        @close-settings="settings?.closeWidget(widget.id)"
                      />
                      <craft-card
                        v-else
                        class="item block"
                        :class="{unavailable: itemFor(widget).unavailable}"
                        :data-colspan="widget.colspan"
                      >
                        <h2 class="cp-h3">{{ widgetName(widget) }}</h2>
                        <p class="text-(--c-text-quiet)">
                          {{
                            itemFor(widget).unavailable
                              ? t(
                                  'Members of this group can’t use this widget, so it’s left off their dashboards.'
                                )
                              : t('This widget has nothing to show.')
                          }}
                        </p>
                      </craft-card>
                    </template>
                  </div>
                </template>
              </section>
            </div>
          </div>
          <DashboardSettings
            id="widget-settings"
            ref="settings"
            class="dashboard-default__settings"
            :tabs="settingsTabs"
            :selected-tab="selectedTab"
            :columns="columns"
            :busy="busy"
            :colors="widgetColors"
            :resettable="false"
            :read-only="readOnly"
            :widget-types="newWidgetTypes"
            :removed-widgets="removedWidgets"
            @restore-widget="
              (key, tab) =>
                restore(
                  items.find((item) => item.key === key)!,
                  tab
                )
            "
            @add-widget="(type, tab) => add(type, tab)"
            :preview="(widget) => preview(itemFor(widget))"
            @remove="remove"
            @reorder="reorder"
            @move="move"
            @resize="(widget, colspan) => update(widget, {colspan})"
            @recolor="(widget, color) => update(widget, {color})"
            @add-tab="addTab"
            @rename-tab="renameTab"
            @remove-tab="removeTab"
            @reorder-tabs="moveTab"
            @saved="(widget, result) => saved(widget.id, result)"
            @cancel="(widget) => widget.id < 0 && cancel(widget.id)"
            @highlight="(widget) => (highlightedId = widget?.id ?? null)"
          >
            <!-- Removed widgets are in the New widget menus instead. -->
            <template v-if="!isDefault && removedTabs.length" #removed>
              <section
                class="dashboard-removed"
                aria-labelledby="dashboard-removed-heading"
              >
                <h3 id="dashboard-removed-heading" class="cp-h4 mb-sm">
                  {{ t('Removed tabs') }}
                </h3>
                <ul class="m-0 p-0 flex flex-wrap gap-sm list-none">
                  <li v-for="tab in removedTabs" :key="tab.key">
                    <craft-button
                      type="button"
                      size="small"
                      icon="arrow-rotate-left"
                      .disabled="readOnly"
                      @click="restoreTab(tab)"
                      >{{ t('Restore {name}', {name: tab.name}) }}</craft-button
                    >
                  </li>
                </ul>
              </section>
            </template>
          </DashboardSettings>
        </div>
      </section>

      <section
        v-if="groupsTableNode"
        id="dashboard-groups"
        class="hidden py-md"
      >
        <p class="mb-xl max-w-prose">
          {{
            t(
              'User group overrides, building on the default dashboard. Users in more than one user group get the first matching dashboard.'
            )
          }}
        </p>

        <AdminTableNode
          :node="groupsTableWithoutCreate!"
          :on-refresh="refreshGroupsTable"
        />

        <div v-if="groupsTableNode.props.createMenuItems?.length" class="mt-lg">
          <CreateActionButton
            :label="groupsTableNode.props.createLabel"
            :menu-items="groupsTableNode.props.createMenuItems"
            variant="dashed"
          />
        </div>
      </section>
    </CpContainer>
  </div>
</template>

<style scoped>
  /* Over the sidebar's dots, which would run through its text. */
  .dashboard-removed {
    margin-block-start: var(--c-spacing-xl);
    background-color: var(--c-surface-default);
  }

  .dashboard-default__intro {
    margin-block: var(--c-spacing-md) var(--c-spacing-xl);
  }

  /* The builder, with its settings beside it, divided by a hairline that
     runs the pane's full height. */
  .dashboard-default__workspace {
    container: dashboard-default / inline-size;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    border: 1px solid var(--fld-hairline);
    border-radius: var(--c-radius-md);
    overflow: clip;
  }

  .dashboard-default__main {
    padding: var(--c-spacing-lg);
  }

  /* The settings take the place of a widget column, and are about as wide
     as one. Once the builder would have had three widget columns on its own
     (3 × 320px of grid, plus its padding), they sit beside it, as wide as
     one of those columns, rounded down to a whole number of dots and less a
     pixel, so the outlines inside them fall on the dots and the builder
     keeps room for the rest. They're a fourth or fifth of the width once
     the builder would have had four or five; beside the settings, it has at
     most four.

     Container queries can't read custom properties, so the padding is
     spelled out. The grid counts columns in whole pixels, rounded, hence
     the half pixels. */
  @container dashboard-default (width >= calc(3 * 320px + 2rem - 0.5px)) {
    .dashboard-default__settings {
      inline-size: calc(
        round(down, (100cqi - 2rem) / 3, var(--c-spacing-lg)) - 1px
      );
      /* The sidebar's dots start level with the top of the builder's tab
         rail, or of its widgets when it has none. */
      --dashboard-settings-dots-top: var(--c-spacing-lg);
    }
  }

  @container dashboard-default (width >= calc(4 * 320px + 2rem - 0.5px)) {
    .dashboard-default__settings {
      inline-size: calc(
        round(down, (100cqi - 2rem) / 4, var(--c-spacing-lg)) - 1px
      );
    }
  }

  @container dashboard-default (width >= calc(5 * 320px + 2rem - 0.5px)) {
    .dashboard-default__settings {
      inline-size: calc(
        round(down, (100cqi - 2rem) / 5, var(--c-spacing-lg)) - 1px
      );
    }
  }

  /* Narrower, the settings go below, divided by a hairline along their top
     instead. */
  @container dashboard-default (width < calc(3 * 320px + 2rem - 0.5px)) {
    .dashboard-default__main,
    .dashboard-default__settings {
      grid-column: 1 / -1;
    }

    .dashboard-default__settings::before {
      inset-block: 0 auto;
      inset-inline: 0;
      border-inline-start: 0;
      border-block-start: 1px solid var(--fld-hairline);
    }
  }

  .dashboard-tabs {
    margin-block-end: var(--c-spacing-lg);
  }

  /* The first tab's label and selected indicator start where the rail does,
     its hover fill hanging past it. */
  .dashboard-page-tabs > craft-tab:first-of-type,
  .dashboard-tabs > craft-tab:first-of-type {
    margin-inline-start: calc(-1 * var(--c-tab-padding-inline));
  }
  .dashboard-grid {
    position: relative;
    margin-block-end: var(--c-spacing-lg);
  }
  .item {
    margin-block-end: 14px;
  }
  /* A widget the group's members can't have isn't rendered, so it's drawn
     dashed, like a placeholder. */
  craft-card.unavailable::part(base) {
    background: none;
    border-style: dashed;
  }
  .dashboard-grid
    :deep(craft-card:not([data-color]):not([active])::part(header)) {
    background-color: var(--c-card-header-fill-neutral);
  }
  .dashboard-grid
    :deep(craft-card[data-color='white']:not([active])::part(header)) {
    background-color: var(--c-card-header-fill-white);
  }
  .dashboard-grid :deep(craft-card::part(header)) {
    padding-block: var(--c-spacing-md);
    padding-inline: clamp(
      var(--c-spacing-lg),
      2cqi + var(--c-spacing-md),
      calc(var(--c-spacing) * 6)
    );
  }
</style>
