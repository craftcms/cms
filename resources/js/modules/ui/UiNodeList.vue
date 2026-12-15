<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/button-group/button-group';
  import '@craftcms/ui/components/icon/icon';
  import {t} from '@craftcms/ui/utilities/translate';
  import {cancelIdle, whenIdle} from '@craftcms/ui/utilities/idle';
  import {
    computed,
    onBeforeUnmount,
    onMounted,
    provide,
    ref,
    shallowRef,
    watch,
    inject,
  } from 'vue';
  import {useIsSlideout} from '@/common/composables/screen';
  import UiNode from './UiNode.vue';
  import {UiFieldOutletsKey} from './fieldOutlets';
  import {
    fieldId,
    inputId,
    nodeHasErrors,
    routeErrorsToOutlets,
    scopedId,
    UiActiveTab,
    UiFieldIdScope,
    uiTabPanelId,
    visitControls,
  } from './runtime';
  import {
    isSidebarTab,
    forSidebar,
    type SidebarTabNode,
    type SidebarTabOutlets,
  } from './sidebarTabs';
  import type {UiChange, UiNodePayload, UiPayload} from './types';

  const props = defineProps<{
    nodes: UiNodePayload[];
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
    /** Where sidebar tabs render. Without it, they're shown as ordinary tabs. */
    sidebarTabOutlets?: SidebarTabOutlets;
    /** Where the tab strip renders, rather than above the fields. */
    tabsOutlet?: HTMLElement | null;
  }>();
  /**
   * A slideout sits over a page whose URL is about what's behind it, so its
   * tabs leave the hash alone.
   */
  const isSlideout = useIsSlideout();
  const idScope = inject(UiFieldIdScope, undefined);

  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();
  const tabs = computed(() =>
    props.nodes.filter(
      (
        node
      ): node is UiNodePayload<{
        label: string;
        icon?: string;
        deferred?: boolean;
      }> & {
        uid: string;
      } =>
        node.component === 'craft:tab' && node.uid != null && !inSidebar(node)
    )
  );

  /**
   * The first of the sidebar tabs shown as ordinary ones, after the others,
   * which starts their group at the end of the strip.
   */
  const firstSidebarTabUid = computed(
    () =>
      tabs.value.find(
        (tab, index) =>
          index > 0 &&
          isSidebarTab(tab) &&
          !isSidebarTab(tabs.value[index - 1]!)
      )?.uid
  );

  const fieldOutlets = inject(UiFieldOutletsKey, null);

  /** Where a field renders instead of here, if anywhere. */
  function fieldOutlet(node: UiNodePayload): HTMLElement | null | undefined {
    return fieldOutlets && node.control
      ? fieldOutlets(String(node.props.layoutUid ?? node.uid))
      : undefined;
  }

  function inSidebar(node: UiNodePayload): node is SidebarTabNode {
    return Boolean(props.sidebarTabOutlets) && isSidebarTab(node);
  }

  function sidebarOutlet(node: UiNodePayload): HTMLElement | undefined {
    return node.uid ? props.sidebarTabOutlets?.get(node.uid) : undefined;
  }
  const activeTab = ref<string | null>(null);

  watch(
    tabs,
    (currentTabs) => {
      if (!currentTabs.some((tab) => tab.uid === activeTab.value)) {
        activeTab.value = currentTabs[0]?.uid ?? null;
      }
    },
    {immediate: true}
  );

  // Only the outermost list reports, so a nested UI's tabs don't stand in for the page's. A list without tabs, such
  // as the sidebar's, leaves the page's selection alone.
  const reportedActiveTab = inject(UiActiveTab, null);
  provide(UiActiveTab, null);

  if (reportedActiveTab) {
    watch(
      [activeTab, () => tabs.value.length],
      ([uid, count]) => {
        if (count > 0) {
          reportedActiveTab.value = uid;
        }
      },
      {immediate: true}
    );
  }

  /**
   * The tabs whose fields have been rendered. Rendering every tab's fields up
   * front is most of what opening a form with several tabs costs, so only the
   * selected tab's are rendered at first. The rest follow one at a time while
   * the browser is idle, or as soon as they're needed: when the tab is
   * selected, when its fields have errors, so the error summary can link to
   * them, and when it holds the field the URL fragment points at. Once
   * rendered, a tab's fields stay, so what they hold survives switching away.
   *
   * Values don't depend on it: the renderer holds them, so a tab that's never
   * rendered still submits its fields' values.
   */
  const renderedTabs = shallowRef(new Set<string>());
  let idleRender: number | undefined;

  function renderTab(uid: string): void {
    if (!renderedTabs.value.has(uid)) {
      renderedTabs.value = new Set([...renderedTabs.value, uid]);
    }
  }

  function isDeferred(node: UiNodePayload): boolean {
    return (
      tabs.value.length > 1 &&
      node.component === 'craft:tab' &&
      node.uid != null &&
      !renderedTabs.value.has(node.uid)
    );
  }

  /** Tabs the server held back have nothing to render until they arrive. */
  function nextUnrenderedTab(): string | undefined {
    return tabs.value.find(
      (tab) => !renderedTabs.value.has(tab.uid) && !tab.props.deferred
    )?.uid;
  }

  function renderNextTabWhenIdle(): void {
    if (idleRender !== undefined || !nextUnrenderedTab()) {
      return;
    }

    idleRender = whenIdle(() => {
      idleRender = undefined;
      const uid = nextUnrenderedTab();

      if (uid) {
        renderTab(uid);
      }
    });
  }

  /** Whether a node holds the field, or the input, `id` names. */
  function nodeHolds(node: UiNodePayload, id: string): boolean {
    let found = false;

    visitControls([node], (control) => {
      found ||=
        scopedId(idScope, fieldId(control.path)) === id ||
        scopedId(idScope, inputId(control.path)) === id;
    });

    return found;
  }

  function fragmentId(): string {
    try {
      return decodeURIComponent(window.location.hash.slice(1));
    } catch {
      return '';
    }
  }

  watch(
    activeTab,
    (uid) => {
      if (uid) {
        renderTab(uid);
      }
    },
    {immediate: true}
  );

  /** The errors each tab is flagged for, with the ones shown in outlets moved there. */
  const tabErrors = computed(() =>
    routeErrorsToOutlets(props.nodes, props.errors)
  );

  function tabHasErrors(tab: UiNodePayload): boolean {
    return nodeHasErrors(tab, tabErrors.value.errors, tabErrors.value.outlets);
  }

  watch(
    () => tabs.value.filter(tabHasErrors).map((tab) => tab.uid),
    (uids) => uids.forEach(renderTab),
    {immediate: true}
  );

  const fragment = fragmentId();

  // Watched, as a deferred tab only holds the field once it arrives.
  if (fragment) {
    watch(
      tabs,
      (currentTabs) =>
        currentTabs
          .filter((tab) => nodeHolds(tab, fragment))
          .forEach((tab) => renderTab(tab.uid)),
      {immediate: true}
    );
  }

  onMounted(renderNextTabWhenIdle);
  watch([renderedTabs, tabs], renderNextTabWhenIdle, {flush: 'post'});
  onBeforeUnmount(() => {
    if (idleRender !== undefined) {
      cancelIdle(idleRender);
    }
  });

  function tabPanelId(tab: (typeof tabs.value)[number]): string {
    return scopedId(idScope, uiTabPanelId(tab.uid, props.scope));
  }

  function panelAttributes(node: UiNodePayload): {id?: string} {
    if (tabs.value.length <= 1 || node.component !== 'craft:tab' || !node.uid) {
      return {};
    }

    return {
      id: `${scopedId(idScope, uiTabPanelId(node.uid, props.scope))}-tab`,
    };
  }

  /**
   * `craft-tabs` owns the selection — clicks, keyboard navigation, and the
   * overflow menu all resolve to a `selectedIndex` — so the panel visibility
   * this component drives follows the strip rather than tracking the
   * interactions itself.
   */
  function onSelectionChanged(event: Event): void {
    const index = (event.target as {selectedIndex?: number} | null)
      ?.selectedIndex;
    const tab = index === undefined ? undefined : tabs.value[index];

    if (tab) {
      activeTab.value = tab.uid;
    }
  }
</script>

<template>
  <!-- UiNodeList -->
  <Teleport v-if="tabs.length > 1" :to="tabsOutlet" :disabled="!tabsOutlet">
    <craft-tabs
      class="ui-node-list__tabs"
      :label="t('Primary fields')"
      :sync-location-hash="isSlideout ? 'false' : null"
      @craft-tab-show="onSelectionChanged"
    >
      <craft-tab
        v-for="tab in tabs"
        slot="tab"
        :key="tab.uid"
        :controls="`${tabPanelId(tab)}-tab`"
        :class="{
          'ui-node-list__tab--sidebar-start': tab.uid === firstSidebarTabUid,
        }"
      >
        <craft-icon
          v-if="tab.props.icon"
          :name="tab.props.icon"
          slot="prefix"
          class="ui-node-list__tab-icon"
        ></craft-icon>
        {{ tab.props.label }}
        <craft-icon
          v-if="tabHasErrors(tab)"
          name="triangle-exclamation"
          :label="t('Errors')"
          slot="suffix"
        />
      </craft-tab>
    </craft-tabs>
  </Teleport>
  <template
    v-for="node in nodes"
    :key="node.uid ?? node.control?.path.join('.')"
  >
    <!-- Sidebar tabs wait, hidden, until their outlet exists; the teleport
      then moves them there without remounting their fields. -->
    <Teleport
      v-if="inSidebar(node)"
      :to="sidebarOutlet(node) ?? 'body'"
      :disabled="!sidebarOutlet(node)"
    >
      <div :hidden="!sidebarOutlet(node)">
        <UiNode
          :node="forSidebar(node)"
          :values="values"
          :errors="errors"
          :touched-paths="touchedPaths"
          :scope="scope"
          :refreshable="refreshable"
          @change="emit('change', $event)"
        />
      </div>
    </Teleport>
    <!-- Fields render in place until their outlet exists, then move there
      without remounting. -->
    <Teleport
      v-else-if="fieldOutlets && node.control"
      :to="fieldOutlet(node) ?? 'body'"
      :disabled="!fieldOutlet(node)"
    >
      <UiNode
        :node="node"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="refreshable"
        @change="emit('change', $event)"
      />
    </Teleport>
    <UiNode
      v-else
      :node="node"
      :initially-hidden="
        node.component === 'craft:tab' && node.uid !== activeTab
      "
      :deferred="isDeferred(node)"
      v-bind="panelAttributes(node)"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :scope="scope"
      :refreshable="refreshable"
      @change="emit('change', $event)"
    />
  </template>
</template>

<style scoped>
  .ui-node-list__tab--sidebar-start {
    margin-inline-start: auto;
  }

  /* The labels start where a first field would, as if there were no tabs. The
     panels follow the strip rather than sit in it, so it spaces them itself. */
  .ui-node-list__tabs {
    margin-block-start: calc(-1 * var(--c-tab-padding-block, 0.5em));
    margin-block-end: var(--c-tabs-gap, var(--c-spacing-lg));
  }

  .ui-node-list__tabs::part(strip) {
    box-sizing: border-box;
    align-items: stretch;
  }

  .ui-node-list__tabs::part(tab-group) {
    align-items: stretch;
  }

  .ui-node-list__tabs craft-tab {
    align-items: center;
  }

  /* A step back from the label, but the selected tab's icon keeps its color. */
  .ui-node-list__tab-icon {
    --c-icon-size: var(--cp-chrome-icon-size);
    color: var(--color-slate-700);
  }

  craft-tab[selected] .ui-node-list__tab-icon {
    color: inherit;
  }
</style>
