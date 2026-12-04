<script setup lang="ts">
  /**
   * An element editor's details panels: Info, the field layout's sidebar
   * tabs, Activity, Versions, and any registered with
   * `Cp.$elementDetailsPanels`, each added to the screen with `ScreenPanel`.
   */
  import {t} from '@craftcms/ui';
  import {computed, defineAsyncComponent, reactive, watch} from 'vue';
  import {
    elementDetailsPanelRegistry,
    type ElementDetailsPanelDescriptor,
  } from '@/bootstrap/element-details-panels';
  import ScreenPanel from '@/common/components/ScreenPanel.vue';
  import {useScreenPanels} from '@/common/composables/screenPanels';
  import ElementActivityTimelineActions from '@/modules/elements/components/ElementActivityTimelineActions.vue';
  import RevisionsList from '@/modules/elements/components/RevisionsList.vue';
  import type {
    ElementEditPayload,
    ElementEditPayloadUpdater,
    ElementFormActionSubmitter,
  } from '@/modules/elements/composables/useElementEditor';
  import type {SidebarTabNode} from '@/modules/ui/sidebarTabs';

  const props = defineProps<{
    payload: ElementEditPayload;
    activityTimelineVersion: number;
    updatePayload: ElementEditPayloadUpdater;
    submitAction: ElementFormActionSubmitter;
    /** Field layout tabs shown as panels, after Info. */
    sidebarTabs?: SidebarTabNode[];
  }>();

  const screenPanels = useScreenPanels();

  // Its comments bring the Markdown editor, which the editor needn't wait for.
  const ElementActivityTimeline = defineAsyncComponent(
    () => import('@/modules/elements/components/ElementActivityTimeline.vue')
  );

  /**
   * Craft's panels whose content mounts the first time they open, and stays
   * mounted after. The timeline only fetches once it's opened anyway, but its
   * comment box would bring the Markdown editor and uploader onto every
   * editor. Registered panels always mount, as plugins may rely on that.
   */
  const MOUNTED_ONCE_OPENED = new Set(['activity']);
  const openedPanelIds = reactive(new Set<string>());

  watch(
    () => screenPanels?.openPanelId.value,
    (panelId) => {
      if (panelId) {
        openedPanelIds.add(panelId);
      }
    },
    {immediate: true}
  );

  function mountsContent(panelId: string): boolean {
    return !MOUNTED_ONCE_OPENED.has(panelId) || openedPanelIds.has(panelId);
  }

  const corePanels: ElementDetailsPanelDescriptor[] = [
    {
      id: 'activity',
      label: t('Activity'),
      icon: 'wave-pulse',
      component: ElementActivityTimeline,
      headerActionsComponent: ElementActivityTimelineActions,
      order: 10,
      // Its events scroll above the comment box, which stays put.
      scrollsItself: true,
      visible: (payload) => payload.activityTimelineUrl !== null,
      props: ({payload, active, refreshToken}) => ({
        payload,
        active,
        refreshToken,
      }),
    },
    {
      id: 'revisions',
      label: t('Versions'),
      icon: 'clock-rotate-left',
      component: RevisionsList,
      order: 20,
      props: ({payload}) => ({payload}),
    },
  ];

  /** The panels rendered from a component: Craft's and registered ones. */
  const componentPanels = computed(() =>
    [...corePanels, ...elementDetailsPanelRegistry.panels].filter(
      (panel) => panel.visible?.(props.payload) ?? true
    )
  );

  function componentProps(
    panel: ElementDetailsPanelDescriptor
  ): Record<string, unknown> {
    return (
      panel.props?.({
        payload: props.payload,
        active: screenPanels?.openPanelId.value === panel.id,
        refreshToken: props.activityTimelineVersion,
        updatePayload: props.updatePayload,
        submitAction: props.submitAction,
      }) ?? {}
    );
  }

  function sidebarTabPanelId(tab: SidebarTabNode): string {
    return `layout-tab-${tab.uid}`;
  }

  /**
   * Opens a panel, moving focus into it: to the element `focus` selects in
   * it, when there is one, or else to what the panel focuses itself.
   */
  function select(panelId: string, options?: {focus?: string}): void {
    const selector = options?.focus;

    screenPanels?.open(panelId, {
      focus: selector
        ? () =>
            screenPanels.sections
              .get(panelId)
              ?.querySelector<HTMLElement>(selector)
        : undefined,
    });
  }

  defineExpose({select});
</script>

<template>
  <ScreenPanel id="info" :label="t('Info')" icon="circle-info" :order="0">
    <slot name="info" />
  </ScreenPanel>

  <!-- Between Info (0) and Activity (10), in layout order. Without an icon
       of its own, a tab shows its name's first letter. -->
  <ScreenPanel
    v-for="(tab, index) in sidebarTabs ?? []"
    :id="sidebarTabPanelId(tab)"
    :key="tab.uid"
    :label="tab.props.label"
    :icon="tab.props.icon ?? 'sidebar-flip'"
    :initial-icon="!tab.props.icon"
    :order="1 + index / 100"
  >
    <slot name="sidebar-tab" :tab="tab" />
  </ScreenPanel>

  <ScreenPanel
    v-for="panel in componentPanels"
    :id="panel.id"
    :key="panel.id"
    :label="panel.label"
    :icon="panel.icon"
    :icon-svg="panel.iconSvg"
    :order="panel.order"
    :status="panel.status?.(payload) ?? null"
    :scrolls-itself="panel.scrollsItself"
  >
    <component
      :is="panel.component"
      v-if="mountsContent(panel.id)"
      v-bind="componentProps(panel)"
    />
    <template v-if="panel.headerActionsComponent" #header-actions>
      <component
        :is="panel.headerActionsComponent"
        v-bind="componentProps(panel)"
      />
    </template>
  </ScreenPanel>
</template>
