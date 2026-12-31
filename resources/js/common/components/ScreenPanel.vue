<script setup lang="ts">
  /**
   * Adds a panel to the nearest screen's details column while it's mounted:
   * an icon in the rail, and the panel it opens. The default slot is the
   * panel's content, and `header-actions` goes in its header. The panel is
   * moved into the column while staying in the scope it's written in, so it
   * keeps its bindings and state.
   *
   * ```vue
   * <ScreenPanel id="info" :label="t('Info')" icon="circle-info">
   *   <MetadataDetailsContent :html="html" />
   * </ScreenPanel>
   * ```
   */
  import {computed, onBeforeUnmount, onMounted, useId, watch} from 'vue';
  import {
    useScreenPanels,
    type ScreenPanels,
  } from '@/common/composables/screenPanels';
  import DetailsPanelContent from './DetailsPanelContent.vue';
  import type {DetailsPanel, DetailsPanelStatus} from './detailsPanels';

  const props = defineProps<{
    /** Unique among the screen's panels, and used in the URL hash on a page. */
    id: string;
    label: string;
    icon: string;
    /** See {@link DetailsPanel.iconSvg}. */
    iconSvg?: string;
    /** Show the label's first letter instead of the icon. */
    initialIcon?: boolean;
    /** Where the panel goes in the rail. Lower comes first. */
    order?: number;
    /** See {@link DetailsPanel.atRailEnd}. */
    atRailEnd?: boolean;
    /** See {@link DetailsPanel.iconColor}. */
    iconColor?: string;
    status?: DetailsPanelStatus | null;
    /** See {@link DetailsPanel.alert}. */
    alert?: string | null;
    /** Stays from page to page. See {@link DetailsPanel.persistent}. */
    persistent?: boolean;
    /** See {@link DetailsPanel.closedByDefault}. */
    closedByDefault?: boolean;
    /** The content scrolls itself, so the panel's body doesn't. */
    scrollsItself?: boolean;
    /** What gets focus when the panel is opened from its trigger. Defaults to its heading. */
    initialFocus?: () => HTMLElement | null | undefined;
    /** See {@link DetailsPanel.unlistedInPalette}. */
    unlistedInPalette?: boolean;
    /** See {@link DetailsPanel.withoutTrigger}. */
    withoutTrigger?: boolean;
    /**
     * The screen to add it to, rather than the nearest one, or `null` for
     * none, which keeps its content mounted but out of every rail. The panel
     * moves when it changes, keeping its content's state.
     */
    screen?: ScreenPanels | null;
  }>();

  const nearest = useScreenPanels();
  const panels = computed(() =>
    props.screen === undefined ? nearest : props.screen
  );

  if (import.meta.env.DEV && props.screen === undefined && !nearest) {
    console.warn(
      `[ScreenPanel] “${props.id}” isn't inside a screen, so nothing will show it.`
    );
  }

  const headingId = `screen-panel-${useId()}-heading`;

  const descriptor = computed<DetailsPanel>(() => ({
    id: props.id,
    label: props.label,
    headingId,
    icon: props.icon,
    iconSvg: props.iconSvg,
    initialIcon: props.initialIcon,
    order: props.order,
    atRailEnd: props.atRailEnd,
    iconColor: props.iconColor,
    statusData: props.status ?? null,
    alert: props.alert ?? null,
    persistent: props.persistent,
    closedByDefault: props.closedByDefault,
    scrollsItself: props.scrollsItself,
    initialFocus: props.initialFocus,
    unlistedInPalette: props.unlistedInPalette,
    withoutTrigger: props.withoutTrigger,
  }));

  // Registered once mounted rather than during setup: registering changes the
  // screen, which would otherwise re-render while this is still mounting.
  onMounted(() => {
    watch(
      [descriptor, panels],
      ([panel, screen], [previous, previousScreen]) => {
        if (
          previous &&
          (previous.id !== panel.id || previousScreen !== screen)
        ) {
          previousScreen?.unregister(previous.id);
        }

        screen?.register(panel);
      },
      {immediate: true}
    );
  });

  onBeforeUnmount(() => panels.value?.unregister(props.id));

  const section = computed(() => panels.value?.sections.get(props.id) ?? null);
  const active = computed(() => panels.value?.openPanelId.value === props.id);

  defineSlots<{
    default?(props: {active: boolean}): unknown;
    'header-actions'?(): unknown;
  }>();
</script>

<template>
  <!-- The panel's home until the column renders its section. -->
  <div hidden>
    <Teleport :to="section ?? 'body'" :disabled="!section">
      <DetailsPanelContent :panel="descriptor" @close="panels?.close(id)">
        <template #header-actions>
          <slot name="header-actions"></slot>
        </template>
        <slot :active="active"></slot>
      </DetailsPanelContent>
    </Teleport>
  </div>
</template>
