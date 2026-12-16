import {useAnnouncer} from '@/common/composables/useAnnouncer';
import {useMessages} from '@/modules/messages/useMessages';
import {provideHtmlWidgets} from './htmlWidgets';
import {onElementChanged} from '@/modules/elements/element-instances';
import {useFocusThroughRedraw} from '@/common/composables/useFocusThroughRedraw';
import {tryOnScopeDispose} from '@vueuse/core';

import {
  computed,
  nextTick,
  onUnmounted,
  onMounted,
  ref,
  shallowRef,
  watch,
} from 'vue';
import {actionClient, t} from '@craftcms/ui';
import {router} from '@inertiajs/vue3';
import {Grid} from '@/modules/grid/grid';
import {
  store,
  deleteMethod,
  reorder as reorderWidgets,
  updateColspan,
  updateColor,
  reset as resetWidgets,
  undoReset as undoResetWidgets,
} from '@actions/Dashboard/WidgetsController';
import {moveWidget} from '@actions/Dashboard/DashboardTabsController';
import type {DashboardWidget, WidgetType} from './types';
import {widgetName} from './widgetName';
import {loadSettingsUi} from './settingsUi';

export function useDashboard(
  props: {
    widgets: DashboardWidget[];
    widgetTypes: Record<string, WidgetType>;
    /** The tab being shown, which new widgets go on. */
    selectedTab?: string;
    /** Whether the dashboard differs from the one the user inherits. */
    customized?: boolean;
  },
  options: {
    /**
     * Shows a new widget's settings, which are filled in before it's added.
     * It's in `widgets` with a negative ID until then.
     */
    showNewSettings?: (id: number) => void;
  } = {}
) {
  const messages = useMessages();
  const {announce} = useAnnouncer();

  provideHtmlWidgets();

  const widgets = shallowRef(props.widgets);
  const container = ref<HTMLElement>();
  const ready = ref(false);
  const managing = ref(false);
  const busy = ref(false);
  const columns = ref(4);
  const deleted = shallowRef<DashboardWidget>();
  /** Whether the dashboard was just reset, which Undo can take back. */
  const wasReset = shallowRef(false);
  /**
   * Whether there's anything to reset. Reloads bring it up to date; changes
   * that don't reload anything set it themselves.
   */
  const customized = shallowRef(props.customized ?? false);
  watch(
    () => props.customized,
    (value) => (customized.value = value ?? false)
  );
  let nextId = -1;
  let grid: Grid;
  let mountedElement: HTMLElement;
  const actions = computed(() =>
    Object.entries(props.widgetTypes)
      .filter(([, type]) => type.selectable)
      .map(([type, info]) => ({
        label: info.name,
        iconSvg: info.iconSvg ?? undefined,
        onClick: () => add(type),
      }))
  );
  const savedWidgets = computed(() =>
    widgets.value.filter((widget) => widget.id > 0)
  );

  /** Lays out a grid in the container, and tells plugins it's there. */
  function mountGrid() {
    mountedElement = container.value!;
    grid = new Grid(mountedElement, {
      maxCols: 4,
      onRefreshCols: () => {
        columns.value = grid?.totalCols ?? 4;
      },
    });
    window.dispatchEvent(
      new CustomEvent('craft:dashboard-mounted', {
        detail: {
          element: container.value!,
          grid,
          get widgets() {
            return widgets.value;
          },
          get widgetTypes() {
            return props.widgetTypes;
          },
          add,
          showManager: () => {
            managing.value = true;
          },
        },
      })
    );
  }

  function unmountGrid() {
    grid?.destroy();
    window.dispatchEvent(
      new CustomEvent('craft:dashboard-unmounted', {
        detail: {element: mountedElement},
      })
    );
  }

  onMounted(async () => {
    mountGrid();
    ready.value = true;

    await nextTick();
    refreshGrid();
  });

  onUnmounted(() => {
    ready.value = false;
    unmountGrid();
  });

  // Each dashboard tab's panel has a grid container of its own.
  watch(
    container,
    (element) => {
      if (!ready.value || !element || element === mountedElement) return;
      unmountGrid();
      mountGrid();
      refreshGrid();
    },
    {flush: 'post'}
  );

  /**
   * Widgets whose settings are open. Reloaded widgets remount where their
   * data changed, which would close their settings and lose what's typed, so
   * while any are open, reloads wait, and a reload that lands is set aside
   * and made again once they close.
   */
  const settingsOpen = new Set<number>();
  let reloadQueued = false;
  let reloadAfterSettings = false;
  /** Once the dashboard is left, a reload would reload the page it went to. */
  let left = false;
  tryOnScopeDispose(() => {
    left = true;
  });

  function reloadWidgets() {
    if (!left) router.reload({only: ['widgets']});
  }

  /** The tab `widgets` are on. */
  let widgetsTab = props.selectedTab;

  watch(
    () => props.widgets,
    (value) => {
      // Another tab's widgets are shown straight away. Settings open in the
      // sidebar stay open, as do new widgets' settings, which go on the tab
      // they were added to.
      if (props.selectedTab !== widgetsTab) {
        widgetsTab = props.selectedTab;
        widgets.value = [
          ...value,
          ...widgets.value.filter((widget) => widget.id < 0),
        ];
        return;
      }
      if (settingsOpen.size) {
        reloadAfterSettings = true;
        return;
      }
      widgets.value = value;
    }
  );

  // A focused control in a widget that remounts, such as a Recent Entries
  // link, keeps focus. HTML widgets add their content later.
  useFocusThroughRedraw(
    container,
    widgets,
    () => widgets.value.map(({id}) => id).join(),
    {itemSelector: '.dashboard-widget'}
  );

  watch(widgets, async () => {
    await nextTick();
    refreshGrid();
  });

  function refreshGrid() {
    // A refresh can land after the dashboard unmounts and destroys the grid
    if (!grid?.container) return;

    grid.setItems(
      Array.from(container.value!.children).filter((child) =>
        child.matches('.item')
      )
    );
    grid.refreshCols(true);
    if (!grid.items.length) grid.container.style.height = 'auto';
  }

  /**
   * Makes a change to the dashboard's width, such as showing its settings
   * beside it. If that changes how many columns it has, its widgets slide
   * from where they were into their new places.
   *
   * The grid lays itself out again from a resize observer created before
   * this one, so by the time this one reports, the widgets are in their new
   * places but not yet painted there. A width that's animating, such as
   * while the details column slides, is followed until the column count
   * changes.
   */
  function reflow(change: () => void) {
    const element = container.value;

    if (!element || matchMedia('(prefers-reduced-motion: reduce)').matches) {
      change();
      return;
    }

    const items = () =>
      Array.from(element.children).filter((child): child is HTMLElement =>
        child.matches('.item')
      );
    const rects = () =>
      new Map(items().map((item) => [item, item.getBoundingClientRect()]));
    let before = rects();
    const cols = columns.value;
    const observer = new ResizeObserver(() => {
      if (columns.value === cols) {
        before = rects();
        return;
      }

      observer.disconnect();

      for (const item of items()) {
        const from = before.get(item);
        const to = item.getBoundingClientRect();

        if (from && (from.left !== to.left || from.top !== to.top)) {
          item.animate(
            {
              translate: [
                `${from.left - to.left}px ${from.top - to.top}px`,
                '0 0',
              ],
            },
            {duration: 250, easing: 'ease-out'}
          );
        }
      }
    });

    observer.observe(element);
    setTimeout(() => observer.disconnect(), 400);
    change();
  }

  function refreshTypes() {
    router.reload({only: ['widgetTypes']});
  }

  function settingsToggled(id: number, open: boolean) {
    if (open) {
      settingsOpen.add(id);
    } else {
      settingsOpen.delete(id);
    }

    if (!settingsOpen.size && reloadAfterSettings) {
      reloadAfterSettings = false;
      reloadWidgets();
    }
  }

  // Widgets show elements, such as recent entries and drafts, so they're
  // reloaded when elements are saved, here or in another tab, once for all
  // the elements saved together.
  tryOnScopeDispose(
    onElementChanged(
      () => {
        if (settingsOpen.size) {
          reloadAfterSettings = true;
          return;
        }
        if (reloadQueued) return;
        reloadQueued = true;
        queueMicrotask(() => {
          reloadQueued = false;
          reloadWidgets();
        });
      },
      {includeSelf: true}
    )
  );

  /** A new widget's move onto the tab it was added to, which tabs' widgets wait for. */
  let pendingMove: Promise<unknown> = Promise.resolve();

  /** The tabs new widgets whose settings are being filled in were added to. */
  const newWidgetTabs = new Map<number, string>();

  /** The tab a new widget whose settings are being filled in goes on. */
  function newWidgetTab(id: number): string | undefined {
    return newWidgetTabs.get(id) ?? props.selectedTab;
  }

  function saved(id: number, widget: DashboardWidget | false) {
    const tab = id < 0 ? newWidgetTab(id) : undefined;
    newWidgetTabs.delete(id);
    // One added to a tab that isn't shown goes there, not on screen.
    const elsewhere = isOtherTab(tab);

    widgets.value = widgets.value.flatMap((current) =>
      current.id === id ? (widget && !elsewhere ? [widget] : []) : [current]
    );
    refreshTypes();

    // A new widget is saved by its settings form, which doesn't know the
    // tab, so it's moved onto the tab it was added to once it's saved.
    if (widget && tab) {
      pendingMove = actionClient
        .post(moveWidget.url(), {id: widget.id, tab})
        .then(() => {
          if (elsewhere && !left) router.reload({only: ['dashboardTabs']});
        })
        .catch(() => messages.error(t('Couldn’t save widget.')));
    }
  }

  function cancel(id: number) {
    newWidgetTabs.delete(id);
    widgets.value = widgets.value.filter((widget) => widget.id !== id);
  }

  /** Adds a widget to the tab shown, or given `tab`, another one. */
  async function add(type: string, tab = props.selectedTab) {
    const info = props.widgetTypes[type]!;

    if (info.hasSettings) {
      if (busy.value) return;

      // Its settings are shown once they've loaded.
      busy.value = true;
      const id = nextId--;
      let settingsUi;

      try {
        settingsUi = await loadSettingsUi({type}, `newwidget${-id}-settings`);
      } catch {
        messages.error(t('Couldn’t load widget settings.'));
        return;
      } finally {
        busy.value = false;
      }

      widgets.value = [
        ...widgets.value,
        {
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
      ];
      if (tab) newWidgetTabs.set(id, tab);
      options.showNewSettings?.(id);
      return;
    }

    if (busy.value) return;

    busy.value = true;

    try {
      const {data} = await actionClient.post(store.url(), {type, tab});
      if (isOtherTab(tab)) {
        router.reload({only: ['dashboardTabs']});
      } else if (data.info) {
        widgets.value = [...widgets.value, data.info];
      }
      refreshTypes();
    } catch {
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  /** The tab the deleted widget was on, which Undo puts it back on. */
  let deletedTab: string | undefined;

  /** Whether `tab` is another tab than the one shown, whose widgets aren't loaded. */
  function isOtherTab(tab?: string): tab is string {
    return !!tab && tab !== props.selectedTab;
  }

  /**
   * Deletes a widget, from the tab shown or, given `tab`, another one.
   * Resolves once it's gone from the tab's list, with whether it was deleted
   * and the list shows it. When the list doesn't reload, it's still deleted,
   * and can be undone, but resolves `false`, as the list hasn't changed.
   */
  async function remove(widget: DashboardWidget, tab?: string) {
    if (busy.value) return false;

    busy.value = true;

    try {
      await actionClient.post(deleteMethod.url(), {id: widget.id});

      let shown = true;
      if (isOtherTab(tab)) {
        shown = await reloaded({only: ['dashboardTabs']});
      } else {
        cancel(widget.id);
      }
      deleted.value = widget;
      deletedTab = tab;
      wasReset.value = false;
      refreshTypes();

      return shown;
    } catch {
      messages.error(t('Couldn’t delete widget.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  async function undo() {
    if (!deleted.value || busy.value) return;

    busy.value = true;

    try {
      const {data} = await actionClient.post(store.url(), {
        id: deleted.value.id,
        type: deleted.value.type,
        settings: deleted.value.settings,
        color: deleted.value.color,
        tab: deletedTab,
      });

      // An inherited widget comes back in its own place, and one from another
      // tab goes back there, so the dashboard reloads to show it. Others are
      // added at the end.
      if (data.restored || isOtherTab(deletedTab)) {
        if (!left) router.reload({only: ['widgets', 'dashboardTabs']});
      } else if (data.info) {
        widgets.value = [...widgets.value, data.info];
      }
      deleted.value = undefined;
      refreshTypes();
    } catch {
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  async function reorder(from: number, to: number) {
    if (busy.value || from === to) return;

    const order = [...savedWidgets.value];
    order.splice(to, 0, order.splice(from, 1)[0]!);
    busy.value = true;

    // Shown in the new order while it saves, as soon as it's dropped, and
    // back in the old one if saving fails.
    const previous = widgets.value;
    widgets.value = [
      ...order,
      ...widgets.value.filter((widget) => widget.id < 0),
    ];

    try {
      await actionClient.post(reorderWidgets.url(), {
        ids: JSON.stringify(order.map((widget) => widget.id)),
      });
      customized.value = true;

      const moved = order[to]!;
      announce(
        t('Moved {name} to position {position}', {
          name: widgetName(moved),
          position: to + 1,
        })
      );
    } catch {
      widgets.value = previous;
      messages.error(t('Couldn’t reorder widgets.'));
    } finally {
      busy.value = false;
    }
  }

  async function resize(widget: DashboardWidget, colspan: number) {
    if (busy.value) return;

    busy.value = true;

    try {
      await actionClient.post(updateColspan.url(), {id: widget.id, colspan});
      customized.value = true;

      widgets.value = widgets.value.map((current) =>
        current.id === widget.id ? {...current, colspan} : current
      );
    } catch {
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  /** Gives a widget a color, or none with `null`. */
  async function recolor(
    widget: DashboardWidget,
    color: CraftCms.Cms.Shared.Enums.Color | null
  ) {
    if (busy.value) return;

    busy.value = true;

    // Shown while it saves, so a failed save changes the color back,
    // and with it the color select, which keeps whatever was picked.
    const show = (value: CraftCms.Cms.Shared.Enums.Color | null) => {
      widgets.value = widgets.value.map((current) =>
        current.id === widget.id ? {...current, color: value} : current
      );
    };
    show(color);

    try {
      await actionClient.post(updateColor.url(), {id: widget.id, color});
      customized.value = true;
    } catch {
      show(widget.color);
      messages.error(t('Couldn’t save widget.'));
    } finally {
      busy.value = false;
    }
  }

  /**
   * Puts the dashboard back to the one the user inherits, resolving once
   * that has loaded, so its message can take focus, with whether it was.
   */
  async function reset(): Promise<boolean> {
    if (busy.value) return false;

    busy.value = true;

    try {
      await actionClient.post(resetWidgets.url());
      deleted.value = undefined;
      wasReset.value = true;
      customized.value = false;
      managing.value = false;
      // Its message shows whether or not the reload lands, so it can take
      // focus either way.
      await reloadAfterReset();

      return true;
    } catch {
      messages.error(t('Couldn’t reset dashboard.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  /**
   * Puts back the dashboard the user just reset, resolving once it's loaded
   * with whether it was put back.
   */
  async function undoReset(): Promise<boolean> {
    if (!wasReset.value || busy.value) return false;

    busy.value = true;

    try {
      await actionClient.post(undoResetWidgets.url());
      wasReset.value = false;
      await reloadAfterReset();

      return true;
    } catch {
      messages.error(t('Couldn’t restore dashboard.'));

      return false;
    } finally {
      busy.value = false;
    }
  }

  function reloadAfterReset(): Promise<boolean> {
    return reloaded({
      only: ['widgets', 'widgetTypes', 'dashboardTabs', 'selectedTab'],
    });
  }

  return {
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
    /** Resolves once a new widget is on the tab it was added to. */
    movesSettled: () => pendingMove,
    add,
  };
}

/**
 * Reloads page props, resolving once the reload has finished with whether
 * the new props arrived. A failed or canceled reload leaves them as they were.
 */
export function reloaded(
  options: Parameters<typeof router.reload>[0] = {}
): Promise<boolean> {
  return new Promise((resolve) => {
    let loaded = false;
    router.reload({
      ...options,
      onSuccess: () => {
        loaded = true;
      },
      onFinish: () => resolve(loaded),
    });
  });
}
