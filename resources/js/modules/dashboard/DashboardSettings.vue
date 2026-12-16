<script setup lang="ts">
  /**
   * The dashboard's settings, drawn like a field layout designer's sidebar:
   * each tab with a handle to reorder it, a heading that shows or hides its
   * widgets, and a menu to rename or remove it, then buttons to add a tab and
   * reset the dashboard. Shown in the dashboard's details panel, or always open
   * beside a dashboard being built.
   *
   * Like the designer's, the tabs' outlines fall on the grid of dots behind
   * them, so the gaps between them are a pixel wider than a grid cell, and
   * each tab's widgets are padded out to whole cells. Their widths aren't
   * snapped to the grid, so widgets use the sidebar's full width.
   */
  import {t} from '@craftcms/ui';
  import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import {useResizeObserver} from '@vueuse/core';
  import {computed, nextTick, ref, useTemplateRef, watch} from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import type {ActionItems} from '@/common/types';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import {
    headingTag,
    provideHeadingLevel,
    useSectionHeadingLevel,
  } from '@/common/composables/useHeadingLevel';
  import {isRtl} from '@/common/craft/direction';
  import {shortFormFocusesField} from '@/common/utils/dialog-focus';
  import type {DashboardWidget, WidgetPreview} from './types';
  import WidgetManager from './WidgetManager.vue';
  import WidgetSettings from './WidgetSettings.vue';
  import {widgetName} from './widgetName';

  export type DashboardSettingsTab = {
    key: string;
    name: string;
    widgets: DashboardWidget[];
  };

  const props = withDefaults(
    defineProps<{
      tabs: DashboardSettingsTab[];
      /** The tab the dashboard is showing, which starts out expanded. */
      selectedTab: string;
      columns: number;
      busy: boolean;
      colors: CraftCms.Cms.Shared.Enums.Color[];
      /**
       * Whether they're in a details panel, whose header names them and
       * closes them.
       */
      inPanel?: boolean;
      /** Whether to offer putting the dashboard back to the one inherited. */
      resettable?: boolean;
      /**
       * Whether the dashboard can only be looked at, such as when admin
       * changes aren't allowed. Widgets' settings can still be opened.
       */
      readOnly?: boolean;
      /** The widgets each tab's New widget menu offers. */
      widgetTypes?: {type: string; label: string; iconSvg: string | null}[];
      /**
       * Inherited widgets that were removed, which each tab's New widget menu
       * offers to restore, by the tab they'd return to.
       */
      removedWidgets?: {key: string; label: string; tab: string}[];
      /** Where a widget's settings are sent instead of being saved. */
      preview?: (widget: DashboardWidget) => WidgetPreview | undefined;
      /**
       * Shows a widget's settings somewhere else, such as a slideout, rather
       * than in place of the tabs.
       */
      editWidget?: (widget: DashboardWidget, tab: string) => void;
    }>(),
    {
      inPanel: false,
      resettable: true,
      readOnly: false,
      widgetTypes: () => [],
      removedWidgets: () => [],
      preview: () => undefined,
    }
  );

  const emit = defineEmits<{
    remove: [widget: DashboardWidget, tab: string];
    resize: [widget: DashboardWidget, colspan: number, tab: string];
    recolor: [
      widget: DashboardWidget,
      color: CraftCms.Cms.Shared.Enums.Color | null,
      tab: string,
    ];
    reorder: [tab: string, from: number, to: number];
    /** Move a widget to another tab, at `index` in it if given. */
    move: [widget: DashboardWidget, to: string, from: string, index?: number];
    addTab: [];
    /** Add a widget of a type to a tab. */
    addWidget: [type: string, tab: string];
    /** Restore a removed inherited widget to a tab. */
    restoreWidget: [key: string, tab: string];
    renameTab: [key: string];
    removeTab: [key: string];
    reorderTabs: [from: number, to: number];
    reset: [];
    /** A widget's settings were saved, giving the widget as saved. */
    saved: [
      widget: DashboardWidget,
      saved: DashboardWidget | false,
      tab: string,
    ];
    /** A widget's settings were cancelled. */
    cancel: [widget: DashboardWidget, tab: string];
    /** A widget's settings form showed or went away. */
    settingsToggled: [widget: DashboardWidget, open: boolean];
    /** The widget whose row is hovered, to point it out on the dashboard. */
    highlight: [widget: DashboardWidget | null];
  }>();

  /** Whether changes can't be made, for now or at all. */
  const locked = computed(() => props.busy || props.readOnly);

  // Off the panel, their own heading comes under the page's; in it, the
  // panel's header names them, so the tabs come straight under that.
  const sectionLevel = useSectionHeadingLevel();
  const tabLevel = props.inPanel ? sectionLevel + 1 : sectionLevel + 2;
  provideHeadingLevel(tabLevel);

  const heading = useTemplateRef<HTMLElement>('heading');
  const root = useTemplateRef<HTMLElement>('root');

  /**
   * The widget whose settings are shown in place of the tabs, as a view to
   * go back from, like a slideout over Live Preview's editor.
   */
  const editingId = ref<number | null>(null);

  /**
   * Whether the widget's settings are being saved. They stay open until it's
   * done, so the saved widget is added and goes on its tab.
   */
  const saving = ref(false);
  const editing = computed(() => {
    for (const tab of props.tabs) {
      const widget = tab.widgets.find(({id}) => id === editingId.value);
      if (widget) return {widget, tab: tab.key};
    }

    return null;
  });

  /**
   * Shows a widget's settings, keeping its tab expanded to go back to.
   */
  async function edit(id: number) {
    const tab = props.tabs.find(({widgets}) =>
      widgets.some((widget) => widget.id === id)
    );

    // Switching away would lose the saved widget, as with going back.
    if (!tab || saving.value) return;

    if (props.editWidget) {
      props.editWidget(
        tab.widgets.find((widget) => widget.id === id)!,
        tab.key
      );
      return;
    }

    expanded.value = new Set([...expanded.value, tab.key]);
    editingId.value = id;
    await nextTick();
    heading.value?.scrollIntoView({block: 'nearest'});

    // The settings focus their first field themselves, other than on phones
    // and tablets.
    if (!shortFormFocusesField()) {
      heading.value?.focus();
    }
  }

  /**
   * Goes back to the tabs, focusing the button the settings were opened
   * from. A new widget isn't added unless its settings were saved.
   */
  async function back() {
    const current = editing.value;

    if (saving.value) return;

    if (!current) return;

    if (current.widget.id < 0) {
      emit('cancel', current.widget, current.tab);
    }

    editingId.value = null;

    await nextTick();
    (widgetActionsButton(current.widget.id) ?? heading.value)?.focus();
  }

  /** The button that opens a widget's menu in its row. */
  function widgetActionsButton(id: number) {
    return document.querySelector<HTMLElement>(
      `[data-widget-actions="${id}"] [slot="invoker"]`
    );
  }

  /** The widget whose settings form is showing, to say when it goes. */
  let formWidget: DashboardWidget | undefined;

  function formToggled(open: boolean) {
    if (open) formWidget = editing.value!.widget;
    if (formWidget) emit('settingsToggled', formWidget, open);
  }

  function saved(result: DashboardWidget | false) {
    const current = editing.value!;
    saving.value = false;
    editingId.value = null;
    emit('saved', current.widget, result, current.tab);
    nextTick(() => widgetActionsButton((result || current.widget).id)?.focus());
  }

  /**
   * Where focus goes once a widget or tab taken from the list is gone: chosen
   * when the action is taken, from the tabs as they were, and focused when the
   * dashboard calls {@link restoreFocus} after it has made the change.
   */
  type FocusTarget = {widget: number; tab: string} | {tabName: string};
  let pendingFocus: FocusTarget | null = null;

  /** Moves a widget to another tab from its handle's menu. */
  function moveFromMenu(widget: DashboardWidget, to: string, from: string) {
    pendingFocus = {widget: widget.id, tab: to};
    emit('move', widget, to, from);
  }

  /** Removes a widget, then focuses the next row, the previous, or its tab. */
  function removeWidget(widget: DashboardWidget, tab: string) {
    const widgets = props.tabs.find(({key}) => key === tab)?.widgets ?? [];
    const index = widgets.findIndex(({id}) => id === widget.id);
    const neighbor = widgets[index + 1] ?? widgets[index - 1];

    pendingFocus = neighbor ? {widget: neighbor.id, tab} : {tabName: tab};
    emit('remove', widget, tab);
  }

  /** Removes a tab, then focuses the tab before it. */
  function removeTabFromMenu(key: string) {
    const index = props.tabs.findIndex((tab) => tab.key === key);
    const previous = props.tabs[index - 1] ?? props.tabs[index + 1];

    pendingFocus = previous ? {tabName: previous.key} : null;
    emit('removeTab', key);
  }

  /** The control a focus target names, once it's on the page. */
  async function focusTargetElement(
    target: FocusTarget
  ): Promise<HTMLElement | null> {
    const key = 'tab' in target ? target.tab : target.tabName;
    const tab = `[data-tab-key="${CSS.escape(key)}"]`;

    if ('widget' in target) {
      const handle = root.value?.querySelector<CraftReorderButton>(
        `${tab} [data-widget-id="${target.widget}"] craft-reorder-button`
      );

      // The handle's button is in its shadow root, which a handle just added,
      // as on a moved widget, hasn't rendered yet. The handle itself can't
      // take focus.
      await handle?.updateComplete;
      return (
        handle?.shadowRoot?.querySelector<HTMLElement>('craft-button') ?? null
      );
    }

    return (
      root.value?.querySelector<HTMLElement>(
        `${tab} .dashboard-settings__tab-name craft-button`
      ) ?? null
    );
  }

  /**
   * Focuses what the last move or removal chose, opening its tab if it's
   * collapsed. Called by the dashboard once the change is made, so nothing
   * happens after a removal that was canceled or failed.
   */
  async function restoreFocus() {
    const target = pendingFocus;
    pendingFocus = null;

    if (!target) return;

    const tab = 'tab' in target ? target.tab : target.tabName;
    expanded.value = new Set([...expanded.value, tab]);
    await nextTick();

    (
      (await focusTargetElement(target)) ??
      heading.value ??
      root.value?.querySelector<HTMLElement>(
        '.dashboard-settings__tab-name craft-button'
      )
    )?.focus();
  }

  defineExpose({
    /** Shows a widget's settings in place of the tabs. */
    openWidget: edit,
    /** Goes back from a widget's settings to the tabs. */
    closeWidget(id: number) {
      if (editingId.value === id) back();
    },
    restoreFocus,
  });

  const tabContents = useTemplateRef<HTMLElement[]>('tabContents');

  /**
   * Pads each tab's widgets out to whole grid cells, less a pixel for the
   * outline, so the next tab's outline lands on the grid too.
   */
  useResizeObserver(
    () => {
      // Vue fills the ref's array in place, so read the tabs' keys too, or
      // tabs added or replaced later would never be observed.
      void props.tabs.map(({key}) => key).join();
      return tabContents.value ?? [];
    },
    (entries) => {
      // A grid cell, as the inline padding is one.
      const cell = parseFloat(getComputedStyle(root.value!).paddingInlineStart);

      for (const {target} of entries) {
        const content = target.parentElement!;
        const style = getComputedStyle(content);
        const height =
          target.getBoundingClientRect().height +
          parseFloat(style.paddingBlockStart) +
          parseFloat(style.paddingBlockEnd);
        content.style.minBlockSize = cell
          ? `${Math.ceil((height + 1) / cell) * cell - 1}px`
          : '';
      }
    }
  );

  const expanded = ref(new Set([props.selectedTab]));

  // A tab the dashboard switches to, such as one just added, is opened too.
  watch(
    () => props.selectedTab,
    (key) => {
      expanded.value = new Set([...expanded.value, key]);
    }
  );

  function toggle(key: string) {
    const keys = new Set(expanded.value);

    if (!keys.delete(key)) {
      keys.add(key);
    }

    expanded.value = keys;
  }

  const collapsedIcon = computed(() =>
    isRtl() ? 'chevron-left' : 'chevron-right'
  );

  /** The other tabs a widget on `tab` can be moved to. */
  function movesFrom(tab: DashboardSettingsTab) {
    return props.tabs
      .filter(({key}) => key !== tab.key)
      .map(({key, name}) => ({
        value: key,
        label: t('Move to {place}', {place: name}),
        icon: 'arrow-right',
      }));
  }

  /** A tab's New widget menu items. */
  function newWidgetActions(tab: DashboardSettingsTab): ActionItems {
    const removed = props.removedWidgets.filter(
      ({tab: key}) => key === tab.key
    );

    return [
      ...props.widgetTypes.map(({type, label, iconSvg}) => ({
        label,
        iconSvg: iconSvg ?? undefined,
        onClick: () => emit('addWidget', type, tab.key),
      })),
      ...(removed.length
        ? [
            {
              type: 'group' as const,
              heading: t('Removed'),
              items: removed.map(({key, label}) => ({
                label,
                icon: 'arrow-rotate-left',
                onClick: () => emit('restoreWidget', key, tab.key),
              })),
            },
          ]
        : []),
    ];
  }

  function tabActions(tab: DashboardSettingsTab) {
    return [
      {
        label: t('Rename'),
        icon: 'pencil',
        onClick: () => emit('renameTab', tab.key),
      },
      {
        label: t('Remove'),
        icon: 'trash',
        variant: 'danger',
        disabled: tab.key === 'main',
        disabledReason:
          tab.key === 'main' ? t('The first tab can’t be removed.') : null,
        onClick: () => removeTabFromMenu(tab.key),
      },
    ];
  }

  /** The tab a saved widget is on. */
  function tabOf(widgetId: string | number) {
    return props.tabs.find(({widgets}) =>
      widgets.some(({id}) => id === widgetId && id > 0)
    );
  }

  const {
    setItemRef,
    setHandleRef,
    getDragState,
    getDropIndex,
    getDropIntoId,
    getRowPosition,
  } = useReorderableItems({
    getItemIds: () => props.tabs.map(({key}) => key),
    enabled: () => !locked.value,
    onReorder: (from, to) => emit('reorderTabs', from, to),
    type: 'dashboard-tab',
    // A widget dragged from one tab's list onto another tab moves there, as
    // its handle's Move to menu does.
    dropInto: {
      accepts: ({type, id}, key) =>
        type === 'dashboard-widget' &&
        !locked.value &&
        (tabOf(id)?.key ?? key) !== key,
      onDrop: (key, {id}) => dropIn(String(key), id),
    },
  });

  /** Moves a widget dragged from another tab onto a tab, or into its list at `index`. */
  function dropIn(key: string, id: string | number, index?: number) {
    const from = tabOf(id);
    const widget = from?.widgets.find((widget) => widget.id === id);

    if (from && widget) {
      expanded.value = new Set([...expanded.value, key]);
      // A drop leaves focus where it is, so a target left by a removal that
      // was canceled mustn't be used for it.
      pendingFocus = null;
      emit('move', widget, key, from.key, index);
    }
  }

  const draggingIndex = computed(() =>
    props.tabs.findIndex(({key}) => getDragState(key).type !== 'idle')
  );

  /** Which edge of this tab carries the drop line, as in `WidgetManager`. */
  function dropEdge(index: number): Edge | null {
    const gap = getDropIndex();
    const from = draggingIndex.value;

    if (gap === null || (from !== -1 && (gap === from || gap === from + 1))) {
      return null;
    }

    if (gap === index) return 'top';
    if (gap === index + 1 && index === props.tabs.length - 1) return 'bottom';

    return null;
  }
</script>

<template>
  <div
    ref="root"
    class="dashboard-settings"
    :class="{
      'dashboard-settings--in-panel': inPanel,
      'dashboard-settings--view': editing,
    }"
    :role="inPanel ? undefined : 'region'"
    :aria-labelledby="inPanel ? undefined : 'dashboard-settings-heading'"
  >
    <div v-if="!inPanel || editing" class="dashboard-settings__header">
      <div class="flex items-center gap-md min-w-0">
        <craft-button
          v-if="editing"
          type="button"
          size="small"
          variant="plain"
          icon="arrow-left"
          flush="inline-start"
          .disabled="saving"
          @click="back"
          >{{ t('Back') }}</craft-button
        >
        <component
          :is="headingTag(sectionLevel)"
          v-if="!inPanel"
          id="dashboard-settings-heading"
          ref="heading"
          class="cp-h4 m-0 truncate"
          tabindex="-1"
        >
          {{ editing ? widgetName(editing.widget) : t('Dashboard Layout') }}
        </component>
      </div>
    </div>
    <div v-if="editing" class="dashboard-settings__widget">
      <WidgetSettings
        :key="editing.widget.id"
        :widget="editing.widget"
        :preview="preview(editing.widget)"
        :read-only="readOnly"
        autofocus
        @saved="saved"
        @cancel="back"
        @processing="(processing) => (saving = processing)"
        @vue:mounted="formToggled(true)"
        @vue:before-unmount="
          formToggled(false);
          saving = false;
        "
      />
    </div>
    <!-- Kept while hidden, so the tabs stay padded to the grid (see above). -->
    <div v-show="!editing">
      <ul class="dashboard-settings__tabs">
        <li
          v-for="(tab, index) in tabs"
          :key="tab.key"
          :ref="(el) => setItemRef(el, tab.key)"
          :data-tab-key="tab.key"
          class="fld-tab dashboard-settings__tab"
          :class="{
            'dashboard-settings__tab--collapsed': !expanded.has(tab.key),
            'dashboard-settings__tab--dragging':
              getDragState(tab.key).type !== 'idle',
            'dashboard-settings__tab--drop-target': getDropIntoId() === tab.key,
          }"
        >
          <div class="tabs">
            <div class="tab">
              <component
                :is="headingTag(tabLevel, 0)"
                class="fld-tab__name dashboard-settings__tab-name"
              >
                <craft-button
                  type="button"
                  variant="plain"
                  icon-position="suffix"
                  :icon="expanded.has(tab.key) ? 'chevron-down' : collapsedIcon"
                  :aria-expanded="expanded.has(tab.key)"
                  :aria-controls="`dashboard-settings-tab-${tab.key}`"
                  @click="toggle(tab.key)"
                  >{{ tab.name }}</craft-button
                >
              </component>
              <craft-reorder-button
                class="dashboard-settings__handle"
                :ref="
                  (el: Parameters<typeof setHandleRef>[0]) =>
                    setHandleRef(el, tab.key)
                "
                :label="`${t('Reorder')} ${tab.name}`"
                :position="getRowPosition(index)"
                flush="inline-start"
                .disabled="locked"
                @craft-reorder="
                  emit(
                    'reorderTabs',
                    index,
                    index + ($event.detail.direction === 'up' ? -1 : 1)
                  )
                "
              ></craft-reorder-button>
              <ActionMenu
                v-if="!readOnly"
                icon="gear"
                flush="inline-end"
                :label="`${t('Settings')} ${tab.name}`"
                :actions="tabActions(tab)"
              />
            </div>
          </div>
          <div
            v-show="expanded.has(tab.key)"
            :id="`dashboard-settings-tab-${tab.key}`"
            class="fld-tabcontent"
          >
            <div ref="tabContents">
              <WidgetManager
                :widgets="tab.widgets.filter(({id}) => id > 0)"
                :moves="movesFrom(tab)"
                :columns="columns"
                :busy="locked"
                :colors="colors"
                :empty-label="t('This tab has no widgets.')"
                @remove="(widget) => removeWidget(widget, tab.key)"
                @resize="
                  (widget, colspan) => emit('resize', widget, colspan, tab.key)
                "
                @recolor="
                  (widget, color) => emit('recolor', widget, color, tab.key)
                "
                @reorder="(from, to) => emit('reorder', tab.key, from, to)"
                @move="(widget, to) => moveFromMenu(widget, to, tab.key)"
                @drop-in="(id, index) => dropIn(tab.key, id, index)"
                @edit-settings="(widget) => edit(widget.id)"
                @highlight="(widget) => emit('highlight', widget)"
              />
              <!-- Like a field layout designer tab's Add button. -->
              <ActionMenu
                v-if="!readOnly && newWidgetActions(tab).length"
                class="dashboard-settings__new-widget"
                :label="t('New widget')"
                :actions="newWidgetActions(tab)"
                ><template #invoker
                  ><craft-button
                    slot="invoker"
                    type="button"
                    class="w-full fld-add-btn"
                    variant="dashed"
                    size="small"
                    icon="plus"
                    .disabled="busy"
                    >{{ t('New widget') }}</craft-button
                  ></template
                ></ActionMenu
              >
            </div>
          </div>
          <DropIndicator contained :edge="dropEdge(index)" />
        </li>
      </ul>
      <div v-if="!readOnly" class="dashboard-settings__footer">
        <craft-button
          type="button"
          class="dashboard-settings__new-tab"
          icon="plus"
          .disabled="busy"
          @click="emit('addTab')"
          >{{ t('New tab') }}</craft-button
        >
        <craft-button
          v-if="resettable"
          type="button"
          size="small"
          variant="plain"
          flush="inline-end"
          .disabled="busy"
          @click="emit('reset')"
          >{{ t('Reset to defaults') }}</craft-button
        >
      </div>
      <!-- What's been removed from the dashboard, to restore it from. -->
      <slot name="removed" />
    </div>
  </div>
</template>

<style scoped>
  .dashboard-settings {
    position: relative;
    isolation: isolate;
    box-sizing: border-box;
    min-block-size: 100%;
    padding: var(--c-spacing-lg);
  }

  .dashboard-settings::before,
  .dashboard-settings::after {
    content: '';
    position: absolute;
    inset-block: 0;
    inset-inline-start: 0;
  }

  .dashboard-settings::before {
    border-inline-start: 1px solid var(--fld-hairline);
  }

  /* The panel has its own edge. */
  .dashboard-settings--in-panel::before {
    display: none;
  }

  /* With no header above them, the tabs' outlines need the extra pixel to
     land on a row of dots. */
  .dashboard-settings--in-panel {
    padding-block-start: calc(var(--c-spacing-lg) + 1px);
  }

  /* The first row of dots runs along the top of the hairline, or from
     `--dashboard-settings-dots-top` down, where the page has set it to line
     up with something beside the sidebar. A column falls a pixel before the
     padding, where the outlines of what's in it fall. */
  .dashboard-settings::after {
    z-index: -1;
    inset-block-start: var(--dashboard-settings-dots-top, 0px);
    inset-inline-end: 0;
    background-image: var(--fld-dots);
    background-size: var(--workspace-bg-size);
    background-position: calc(var(--c-spacing-lg) - 1px) 0;
    /* Bands of the background color, so no row of dots is cut by an edge. */
    box-shadow:
      inset 0 2px 0 var(--fld-halo),
      inset 0 -3px 0 var(--fld-halo);
  }

  /* A widget's settings are a form, not something to arrange on the grid. */
  .dashboard-settings--view::after {
    display: none;
  }

  /* Spaced like other compact forms, not like the full-page forms the
     content pane is otherwise set up for. */
  .dashboard-settings__widget {
    --c-field-group-gap: initial;
  }

  .dashboard-settings:dir(rtl)::after {
    background-position: right calc(var(--c-spacing-lg) - 1px) top 0;
  }

  /* Two grid cells tall, with one below it and a pixel more, so the tabs'
     outlines fall on the third row of dots. */
  .dashboard-settings__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--c-spacing-sm);
    block-size: calc(var(--c-spacing-lg) * 2);
    margin-block-end: calc(var(--c-spacing-lg) + 1px);
  }

  .dashboard-settings__tabs {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .dashboard-settings__tab {
    position: relative;
    width: 100%;
    padding-block-end: calc(var(--c-spacing-lg) + 1px);
    padding-inline-end: 0;
  }

  .dashboard-settings__tab .tab {
    padding-inline: var(--c-spacing-md);
  }

  /* Drawn first, though it follows the name in the DOM so heading navigation reaches it. */
  .dashboard-settings__handle {
    order: -1;
  }

  .dashboard-settings__tab-name {
    min-inline-size: 0;
    flex: 1;
  }

  /* With its widgets hidden, the tab stands on its own, rounded all round,
     and a pixel shorter, so its bottom outline is on the grid too. */
  .dashboard-settings__tab--collapsed .tab {
    max-width: 100%;
    block-size: calc(var(--c-spacing-lg) * 2 - 1px);
    border-radius: var(--c-radius-md);
  }

  .dashboard-settings__tab--collapsed .tab::before {
    clip-path: none;
  }

  .dashboard-settings__tab--collapsed .tabs {
    margin-block-end: -10px;
    padding-block-end: 10px;
  }

  .dashboard-settings__tab--dragging {
    opacity: 0.4;
  }

  /* A widget from another tab would move onto this one. */
  .dashboard-settings__tab--drop-target .tab,
  .dashboard-settings__tab--drop-target .fld-tabcontent {
    background-color: var(--c-color-accent-fill-quiet);
  }

  /* Forced colors drops the fill, so the tab's outline marks it instead. */
  @media (forced-colors: active) {
    .dashboard-settings__tab--drop-target .tab::before,
    .dashboard-settings__tab--drop-target .fld-tabcontent {
      outline: 2px solid Highlight;
    }
  }

  .dashboard-settings__new-widget {
    display: block;
    margin-block-start: var(--c-spacing-sm);
  }

  .dashboard-settings :deep(craft-empty) {
    --c-empty-min-height: calc(112rem / 16 + 1px);
  }

  .dashboard-settings__new-widget craft-button {
    --c-size-control-sm: calc(24rem / 16 + 1px);
  }

  .dashboard-settings__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--c-spacing-sm);
  }

  /* Ringed like the tabs, keeping the dots clear of it, and its edge on the
     same grid line as theirs. */
  .dashboard-settings__new-tab {
    --c-button-height: calc(var(--c-size-control-md) + 1px);
    margin-inline-start: -1px;
    translate: 0 -1px;
    border-radius: var(--c-button-radius, var(--c-form-control-radius));
    box-shadow: 0 0 0 3px var(--fld-halo);
  }
</style>
