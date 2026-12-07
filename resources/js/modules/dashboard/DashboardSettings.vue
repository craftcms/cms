<script setup lang="ts">
  /**
   * The dashboard's settings, drawn like a field layout designer's sidebar:
   * each tab with a handle to reorder it, a heading that shows or hides its
   * widgets, and a menu to rename or remove it, then buttons to add a tab and
   * reset the dashboard. Shown beside the dashboard, starting level with the
   * button that opens it, or, without an `anchor`, always open beside a
   * dashboard being built.
   *
   * Like the designer's, the tabs' outlines fall on the grid of dots behind
   * them, so the gaps between them are a pixel wider than a grid cell, and
   * each tab's widgets are padded out to whole cells.
   */
  import {t} from '@craftcms/ui';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import {useEventListener, useResizeObserver} from '@vueuse/core';
  import {
    computed,
    nextTick,
    onMounted,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
  } from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import type {ActionItems} from '@/common/types';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import {isRtl} from '@/common/craft/direction';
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
       * The button that opens the settings, which they and their divider
       * start level with. Without one, the settings are always open, with no
       * Close button, and their divider runs their full height.
       */
      anchor?: HTMLElement | null;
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
    }>(),
    {
      anchor: null,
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
    close: [];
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
  }>();

  /** Whether changes can't be made, for now or at all. */
  const locked = computed(() => props.busy || props.readOnly);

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
   * Whether the settings were opened just for this widget's settings, so
   * there are no tabs to go back to: saving, cancelling or going back
   * closes them instead.
   */
  const standalone = ref(false);

  /**
   * What the settings show. Closing them standalone keeps the widget's
   * settings showing as they slide out, even once a new widget is saved and
   * has another ID.
   */
  const pinned = shallowRef<typeof editing.value>(null);
  const view = computed(() => pinned.value ?? editing.value);

  function finishStandalone() {
    pinned.value = editing.value;
    emit('close');
  }

  /**
   * Shows a widget's settings, keeping its tab expanded to go back to, or
   * with `alone`, as all the settings show.
   */
  async function edit(id: number, alone = false) {
    const tab = props.tabs.find(({widgets}) =>
      widgets.some((widget) => widget.id === id)
    );

    // Switching away would lose the saved widget, as with going back.
    if (!tab || saving.value) return;

    expanded.value = new Set([...expanded.value, tab.key]);
    standalone.value = alone;
    editingId.value = id;
    await nextTick();
    heading.value?.scrollIntoView({block: 'nearest'});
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

    if (standalone.value) {
      finishStandalone();
      return;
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
    if (open) formWidget = view.value!.widget;
    if (formWidget) emit('settingsToggled', formWidget, open);
  }

  function saved(result: DashboardWidget | false) {
    const current = editing.value!;
    // Before the form says so, as saving standalone settings closes them.
    saving.value = false;

    if (standalone.value) {
      pinned.value = current;
      emit('saved', current.widget, result, current.tab);
      emit('close');
      return;
    }

    editingId.value = null;
    emit('saved', current.widget, result, current.tab);
    nextTick(() => widgetActionsButton((result || current.widget).id)?.focus());
  }

  defineExpose({
    /** Whether a widget's settings are being saved, so they can't close yet. */
    saving,
    /**
     * Shows a widget's settings in place of the tabs, or with `alone`, as
     * all the settings show, with no tabs to go back to.
     */
    openWidget: edit,
    /** Goes back from a widget's settings to the tabs. */
    closeWidget(id: number) {
      if (editingId.value === id) back();
    },
    /**
     * Slides the settings out of view, resolving with a function that puts
     * them back, for once they're gone.
     */
    async leave(): Promise<() => void> {
      const animation = slide('out');
      await animation?.finished.catch(() => {});

      return () => animation?.cancel();
    },
  });

  /** Slides the settings in from the end of the page, or out to it. */
  function slide(direction: 'in' | 'out') {
    if (!root.value || matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return null;
    }

    const offscreen = isRtl() ? '-100% 0' : '100% 0';

    return root.value.animate(
      {translate: direction === 'in' ? [offscreen, '0 0'] : ['0 0', offscreen]},
      {
        duration: 200,
        easing: direction === 'in' ? 'ease-out' : 'ease-in',
        fill: direction === 'in' ? 'none' : 'forwards',
      }
    );
  }

  const tabContents = useTemplateRef<HTMLElement[]>('tabContents');

  /**
   * Pads each tab's widgets out to whole grid cells, less a pixel for the
   * outline, so the next tab's outline lands on the grid too.
   */
  useResizeObserver(
    () => tabContents.value ?? [],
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

  /**
   * How far the settings are moved up from where the page puts them, so
   * they start level with the anchor, which is above them, and, as they
   * stick there while the page scrolls, how far down its scrolling area
   * that is and how tall they are, to end a grid cell above its bottom.
   */
  const top = ref(0);
  const stickyTop = ref(0);
  const height = ref(0);

  function measureTop() {
    const parent = root.value?.parentElement;

    if (!props.anchor || !parent) return;

    const anchorTop = props.anchor.getBoundingClientRect().top;
    // Measured from the page rather than the settings, which may be stuck.
    top.value = anchorTop - parent.getBoundingClientRect().top;

    let scroller: HTMLElement | null = parent;
    while (
      scroller &&
      !/auto|scroll/.test(getComputedStyle(scroller).overflowY)
    ) {
      scroller = scroller.parentElement;
    }

    const scrollerTop = scroller
      ? scroller.getBoundingClientRect().top + scroller.clientTop
      : 0;
    stickyTop.value =
      anchorTop - scrollerTop + (scroller?.scrollTop ?? window.scrollY);
    height.value =
      (scroller?.clientHeight ?? window.innerHeight) -
      stickyTop.value -
      parseFloat(getComputedStyle(root.value!).paddingInlineEnd);
  }

  useEventListener(window, 'resize', measureTop);

  // Settings opened from a button come after the dashboard in the page, so
  // focus goes to them rather than leaving keyboard users to Tab past every
  // widget.
  onMounted(() => {
    if (!props.anchor) return;

    measureTop();
    slide('in');
    // Unless they opened at a widget's settings, which focused a field.
    if (!root.value?.contains(document.activeElement)) {
      heading.value?.focus();
    }
  });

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
        onClick: () => emit('removeTab', tab.key),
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
      'dashboard-settings--embedded': !anchor,
      'dashboard-settings--view': view,
    }"
    role="region"
    aria-labelledby="dashboard-settings-heading"
    :style="{
      '--dashboard-settings-top': `${top}px`,
      '--dashboard-settings-sticky-top': `${stickyTop}px`,
      '--dashboard-settings-height': `${height}px`,
    }"
  >
    <div class="dashboard-settings__header">
      <div class="flex items-center gap-md min-w-0">
        <craft-button
          v-if="view && !standalone"
          type="button"
          size="small"
          variant="plain"
          icon="arrow-left"
          flush="inline-start"
          .disabled="saving"
          @click="back"
          >{{ t('Back') }}</craft-button
        >
        <h2
          id="dashboard-settings-heading"
          ref="heading"
          class="cp-h4 m-0 truncate"
          tabindex="-1"
        >
          {{ view ? widgetName(view.widget) : t('Dashboard Settings') }}
        </h2>
      </div>
      <craft-button
        v-if="anchor"
        type="button"
        size="small"
        variant="plain"
        flush="inline-end block"
        icon
        .disabled="saving"
        @click="emit('close')"
      >
        <craft-icon name="xmark" :label="t('Close')"></craft-icon>
      </craft-button>
    </div>
    <div v-if="view" class="dashboard-settings__widget">
      <WidgetSettings
        :key="view.widget.id"
        :widget="view.widget"
        :preview="preview(view.widget)"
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
    <div v-show="!view">
      <ul class="dashboard-settings__tabs">
        <li
          v-for="(tab, index) in tabs"
          :key="tab.key"
          :ref="(el) => setItemRef(el, tab.key)"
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
              <craft-reorder-button
                :ref="
                  (el: Parameters<typeof setHandleRef>[0]) =>
                    setHandleRef(el, tab.key)
                "
                :label="`${t('Reorder')} ${tab.name}`"
                :position="getRowPosition(index)"
                flush="inline"
                .disabled="locked"
                @craft-reorder="
                  emit(
                    'reorderTabs',
                    index,
                    index + ($event.detail.direction === 'up' ? -1 : 1)
                  )
                "
              ></craft-reorder-button>
              <h3 class="fld-tab__name dashboard-settings__tab-name">
                <craft-button
                  type="button"
                  variant="plain"
                  flush="inline"
                  icon-position="suffix"
                  :icon="expanded.has(tab.key) ? 'chevron-down' : collapsedIcon"
                  :aria-expanded="expanded.has(tab.key)"
                  :aria-controls="`dashboard-settings-tab-${tab.key}`"
                  @click="toggle(tab.key)"
                  >{{ tab.name }}</craft-button
                >
              </h3>
              <ActionMenu
                v-if="!readOnly"
                icon="gear"
                flush="inline"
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
                @remove="(widget) => emit('remove', widget, tab.key)"
                @resize="
                  (widget, colspan) => emit('resize', widget, colspan, tab.key)
                "
                @recolor="
                  (widget, color) => emit('recolor', widget, color, tab.key)
                "
                @reorder="(from, to) => emit('reorder', tab.key, from, to)"
                @move="(widget, to) => emit('move', widget, to, tab.key)"
                @drop-in="(id, index) => dropIn(tab.key, id, index)"
                @edit-settings="(widget) => edit(widget.id)"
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
          class="fld-new-tab-btn"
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
    margin-block-start: var(--dashboard-settings-top);
    padding-block: 0 var(--c-spacing-lg);
    padding-inline: var(--c-spacing-lg);
  }

  .dashboard-settings--embedded {
    --dashboard-settings-top: 0px;
    padding-block-start: var(--c-spacing-lg);
  }

  /* Opened from a button, the settings stay in view as the dashboard
     scrolls, and scroll on their own. The hairline is a shadow and the dots
     the background, so the hairline stays put and the dots scroll with
     what's on them. */
  .dashboard-settings:not(.dashboard-settings--embedded) {
    position: sticky;
    inset-block-start: var(--dashboard-settings-sticky-top);
    align-self: start;
    min-block-size: 0;
    block-size: var(--dashboard-settings-height);
    overflow-y: auto;
    overscroll-behavior: contain;
    box-shadow: inset 1px 0 var(--fld-hairline);
    background-image: var(--fld-dots);
    background-size: var(--workspace-bg-size);
    background-position: calc(var(--c-spacing-lg) - 1px) 0;
    background-attachment: local;

    &:dir(rtl) {
      box-shadow: inset -1px 0 var(--fld-hairline);
      background-position: right calc(var(--c-spacing-lg) - 1px) top 0;
    }

    &.dashboard-settings--view {
      background-image: none;
    }

    &::before,
    &::after {
      display: none;
    }
  }

  .dashboard-settings::before,
  .dashboard-settings::after {
    content: '';
    position: absolute;
    inset-block: 0 var(--c-spacing-lg);
    inset-inline-start: 0;
  }

  .dashboard-settings--embedded::before,
  .dashboard-settings--embedded::after {
    inset-block-end: 0;
  }

  .dashboard-settings::before {
    border-inline-start: 1px solid var(--fld-hairline);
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

  /* Whole grid cells wide, less a pixel, so both side outlines are on it. */
  .dashboard-settings__tab .fld-tabcontent {
    inline-size: calc(round(down, 100% + 1px, var(--c-spacing-lg)) - 1px);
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

  .dashboard-settings__new-widget {
    display: block;
    margin-block-start: var(--c-spacing-sm);
  }

  .dashboard-settings__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--c-spacing-sm);
  }
</style>
