<script setup lang="ts">
  /**
   * A screen's details column: a rail of icon buttons, each disclosing one
   * panel. At most one panel is open, and closing it folds the column to the
   * rail. Each screen renders one, for the panels in its registry, which
   * pages and the shell fill with `ScreenPanel`.
   *
   * On a full page the rail is teleported away from the panels, so opening a
   * panel from it moves focus to the panel's heading, and Escape or the
   * panel's close button hands focus back to the rail. Cmd/Ctrl+Shift+\
   * folds or reopens a full page's column from anywhere, leaving focus where
   * it is.
   */
  import '@craftcms/ui/components/badge-indicator/badge-indicator';
  import '@craftcms/ui/components/disclosure/disclosure';
  import {t} from '@craftcms/ui';
  import {useEventListener, useLocalStorage} from '@vueuse/core';
  import {
    nextTick,
    onBeforeUnmount,
    onMounted,
    useTemplateRef,
    watch,
  } from 'vue';
  import type {ComponentPublicInstance} from 'vue';
  import {
    useIsSlideout,
    useScreenDetailsOverlay,
    useScreenDetailsRail,
  } from '@/common/composables/screen';
  import type {
    PanelFocusTarget,
    PreferredPanel,
    ScreenPanels,
  } from '@/common/composables/screenPanels';
  import {usePageClickOutside} from '@/common/composables/usePageClickOutside';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {useShortcut} from '@/common/shortcuts';
  import {topStackedPanel} from '@/common/slideouts/panel-stack';
  import {initialOf} from '@/common/utils/initialIcon';
  import type {DetailsColumnSlide, DetailsPanel} from './detailsPanels';

  export type {DetailsPanel, DetailsPanelStatus} from './detailsPanels';

  const props = withDefaults(
    defineProps<{
      /** The screen's panels. */
      registry: ScreenPanels;
      idPrefix?: string;
      /** Whether the open panel is mirrored in the URL hash. */
      syncLocationHash?: boolean;
      /** Slides the column open, as a panel opens on it folded. */
      reveal?: () => void;
      /** Slides the column shut, before the open panel closes and folds it. */
      conceal?: () => DetailsColumnSlide | null;
    }>(),
    {idPrefix: 'details-panel', syncLocationHash: false}
  );

  const visiblePanels = props.registry.panels;
  const railPanels = props.registry.railPanels;
  const openPanelId = props.registry.openPanelId;
  const closingPanelId = props.registry.closingPanelId;

  /** Where the rail goes when the shell keeps it apart from the panels. */
  const rail = useScreenDetailsRail();

  function triggerId(panelId: string): string {
    return `${props.idPrefix}-${panelId}`;
  }

  function panelElementId(panelId: string): string {
    return `${triggerId(panelId)}-panel`;
  }

  function findPanel(panelId: string | null): DetailsPanel | undefined {
    return visiblePanels.value.find((panel) => panel.id === panelId);
  }

  function isVisible(panelId: string): boolean {
    return findPanel(panelId) !== undefined;
  }

  function hasTrigger(panelId: string): boolean {
    return railPanels.value.some((panel) => panel.id === panelId);
  }

  /**
   * Slideouts don't mirror the open panel in the URL hash, so they remember
   * the panel the person last left open, or that they folded the column,
   * and open the next slideout the same way. A remembered panel this element
   * doesn't have falls back to the first.
   */
  const isSlideout = useIsSlideout();
  const slideoutPanelId = isSlideout
    ? useLocalStorage<string | null>('Slideout.detailsPanel', null)
    : null;

  /**
   * Full pages remember that the person folded the column, and open the next
   * page folded too, until they open a panel again. A panel named in the URL
   * hash still opens.
   */
  const pageFolded = isSlideout
    ? null
    : useLocalStorage<boolean>('Page.detailsFolded', false);

  /** The panel this column would rather open on, for the registry's policy. */
  function preferredPanelId(): PreferredPanel {
    if (slideoutPanelId) {
      return slideoutPanelId.value;
    }

    // A folded column only opens for a hash that names one of its panels, not
    // for one that points elsewhere on the page, such as the skip link's.
    const hashPanelId = locationHashPanelId();
    if (hashPanelId && (!pageFolded?.value || isVisible(hashPanelId))) {
      return hashPanelId;
    }

    return pageFolded?.value ? null : undefined;
  }

  /** The panel the URL hash names, when the column follows the hash. */
  function locationHashPanelId(): string | null {
    return props.syncLocationHash && window.location.hash
      ? window.location.hash.slice(1)
      : null;
  }

  props.registry.start(preferredPanelId());

  // Each page's panels open as they would on a fresh page.
  watch(props.registry.pageGeneration, () => {
    props.registry.startPage(preferredPanelId(), overlaid?.value ?? false);
  });

  watch(visiblePanels, () => {
    // A folded column started without the panel the hash names, when it
    // hadn't arrived yet, so it opens on that panel once it does. Closing a
    // panel drops it from the hash, so this can't reopen one the person closed.
    const hashPanelId = locationHashPanelId();
    if (
      pageFolded?.value &&
      openPanelId.value === null &&
      hashPanelId &&
      isVisible(hashPanelId)
    ) {
      props.registry.startPage(hashPanelId, overlaid?.value ?? false);
      return;
    }

    props.registry.reconcile(preferredPanelId());
  });

  /**
   * The column folds to its rail once the shell overlays it. The width that
   * happens at is the shell's call, so this follows the flag rather than
   * measuring.
   *
   * A panel the shell closed for lack of room comes back once there's room
   * again; one the person closed stays closed. The registry remembers which
   * panel the shell closed, and forgets it as soon as the person opens or
   * closes a panel themselves.
   */
  const overlaid = useScreenDetailsOverlay();

  watch(
    () => overlaid?.value ?? false,
    (isOverlaid) => props.registry.setOverlaid(isOverlaid),
    {immediate: true}
  );

  /** Focuses an element once the panel visibility it depends on has rendered. */
  function focusAfterRender(id: string): void {
    void nextTick(() => document.getElementById(id)?.focus());
  }

  function focusPanel(panelId: string, focus?: PanelFocusTarget): void {
    void nextTick(() => {
      const panel = findPanel(panelId);

      (
        focus?.() ??
        panel?.initialFocus?.() ??
        (panel && document.getElementById(panel.headingId))
      )?.focus();
    });
  }

  function open(
    panelId: string,
    withFocus: boolean,
    focus?: PanelFocusTarget
  ): void {
    // Opened again as it slides shut, it slides back open.
    if (concealing) {
      concealing.reverse();
      concealing = null;
      props.registry.setClosing(null);
    }

    const unfolding = openPanelId.value === null && !(overlaid?.value ?? false);

    props.registry.select(panelId);

    if (unfolding) {
      props.reveal?.();
    }

    updateLocationHash();

    if (hasTrigger(panelId)) {
      if (slideoutPanelId) {
        slideoutPanelId.value = panelId;
      }

      if (pageFolded) {
        pageFolded.value = false;
      }
    }

    if (withFocus) {
      focusPanel(panelId, focus);
    }
  }

  /** The column sliding shut, before the panel closes. */
  let concealing: DetailsColumnSlide | null = null;

  async function close(panelId: string, returnFocus: boolean): Promise<void> {
    if (openPanelId.value !== panelId || concealing) {
      return;
    }

    const slide = overlaid?.value ? null : props.conceal?.();

    if (slide) {
      concealing = slide;
      props.registry.setClosing(panelId);
      await slide.finished;

      // Opened again before it was done.
      if (concealing !== slide) {
        return;
      }

      concealing = null;
      props.registry.setClosing(null);
      // Held shut until the column has folded.
      void nextTick(() => slide.cancel());
    }

    if (!props.registry.deselect(panelId)) {
      return;
    }

    clearLocationHash(panelId);

    // The page that opened it puts focus back itself.
    if (!hasTrigger(panelId)) {
      return;
    }

    if (slideoutPanelId) {
      slideoutPanelId.value = null;
    }

    // An overlaid column is folded by default, so closing it there says
    // nothing about how the person wants the next page.
    if (pageFolded && !(overlaid?.value ?? false)) {
      pageFolded.value = true;
    }

    if (returnFocus) {
      focusAfterRender(triggerId(panelId));
    }
  }

  /**
   * The trigger whose click is being handled. Recorded on the way down, before
   * `craft-disclosure` toggles itself, so the `craft-show` that follows knows a
   * person opened the panel rather than the hash or the shell.
   */
  let clickedPanelId: string | null = null;

  function rememberClick(panelId: string): void {
    clickedPanelId = panelId;
  }

  /**
   * Set once the column starts going away. Every disclosure then disconnects
   * at once.
   */
  let unmounting = false;

  onMounted(() =>
    props.registry.attach({
      open: (panelId, withFocus, focus) => {
        if (isVisible(panelId)) {
          open(panelId, withFocus, focus);
        }
      },
      close,
    })
  );

  onBeforeUnmount(() => {
    unmounting = true;
    props.registry.attach(null);
  });

  function onShow(panelId: string): void {
    const withFocus = clickedPanelId === panelId;
    clickedPanelId = null;

    // `craft-disclosure` reopens its target as it disconnects, so a removed
    // panel announces itself one last time. When all of them disconnect, the
    // last one would otherwise win the URL hash the next page opens.
    if (unmounting) {
      return;
    }

    if (
      (openPanelId.value !== panelId ||
        props.registry.closingPanelId.value === panelId) &&
      isVisible(panelId)
    ) {
      open(panelId, withFocus);
    }
  }

  function onPanelKeydown(event: KeyboardEvent, panelId: string): void {
    if (event.key !== 'Escape' || event.defaultPrevented) {
      return;
    }

    event.stopPropagation();
    close(panelId, true);
  }

  function updateLocationHash(): void {
    if (props.syncLocationHash && openPanelId.value) {
      const url = new URL(window.location.href);
      url.hash = openPanelId.value;
      window.history.replaceState(window.history.state, '', url);
    }
  }

  /** Drops a closed panel from the URL hash, so a reload doesn't reopen it. */
  function clearLocationHash(panelId: string): void {
    if (props.syncLocationHash && window.location.hash === `#${panelId}`) {
      const url = new URL(window.location.href);
      url.hash = '';
      window.history.replaceState(window.history.state, '', url);
    }
  }

  /** The panel the shortcut last folded on this page, to reopen in its place. */
  let foldedPanelId: string | null = null;

  watch(props.registry.pageGeneration, () => {
    foldedPanelId = null;
  });

  const {announce} = useAnnouncer();

  /**
   * Folds the open panel, or reopens the one it folded (the first panel
   * otherwise), as the person would from the rail but without moving focus:
   * the keys are pressed from wherever they're working. Focus only moves when
   * it was inside the panel going away, back to the panel's rail button.
   */
  function toggleFromShortcut(): void {
    const openId = openPanelId.value;

    if (openId) {
      const section = document.getElementById(panelElementId(openId));
      close(openId, !!section?.contains(document.activeElement));
      foldedPanelId = openId;
      announce(t('Sidebar collapsed'));
      return;
    }

    const panelId =
      foldedPanelId && hasTrigger(foldedPanelId)
        ? foldedPanelId
        : railPanels.value[0]?.id;

    if (panelId) {
      open(panelId, false);
      announce(t('Sidebar expanded'));
    }
  }

  if (!isSlideout) {
    useShortcut('Mod+Shift+[Backslash]', toggleFromShortcut, {
      description: () => t('Collapse or expand the sidebar'),
      isAvailable: () => !topStackedPanel() && railPanels.value.length > 0,
    });
  }

  const content = useTemplateRef<HTMLElement>('content');

  // A panel overlaying a page closes on a click elsewhere on it.
  usePageClickOutside(
    () => [content.value, rail ? document.querySelector(rail) : null],
    () =>
      rail !== null && (overlaid?.value ?? false) && openPanelId.value !== null,
    () => close(openPanelId.value!, false)
  );

  useEventListener(window, 'hashchange', () => {
    if (!props.syncLocationHash) {
      return;
    }

    const panelId = window.location.hash.slice(1);
    if (isVisible(panelId)) {
      open(panelId, false);
    }
  });

  /**
   * Keeps the element a panel goes in. One function per panel, so re-rendering
   * doesn't swap the ref, which would let go of the element and move the
   * panel out and back.
   */
  type SectionRef = (element: Element | ComponentPublicInstance | null) => void;

  const sectionRefs = new Map<string, SectionRef>();

  function sectionRef(panelId: string): SectionRef {
    let ref = sectionRefs.get(panelId);

    if (!ref) {
      ref = (element) =>
        props.registry.setSection(
          panelId,
          element instanceof HTMLElement ? element : null
        );
      sectionRefs.set(panelId, ref);
    }

    return ref;
  }
</script>

<template>
  <div class="details-panels">
    <!-- Panels come first: each trigger finds its panel by id when it connects. -->
    <div
      ref="content"
      class="details-panels__content"
      :hidden="openPanelId === null || undefined"
    >
      <section
        v-for="panel in visiblePanels"
        :id="panelElementId(panel.id)"
        :key="panel.id"
        :ref="sectionRef(panel.id)"
        :aria-labelledby="panel.headingId"
        :hidden="openPanelId !== panel.id"
        @keydown="onPanelKeydown($event, panel.id)"
      ></section>
    </div>
    <Teleport defer :to="rail ?? 'body'" :disabled="!rail">
      <div
        class="details-panels__rail"
        :class="{'details-panels__rail--detached': rail}"
        role="group"
        :aria-label="t('Panels')"
        :data-open="String(openPanelId !== null)"
      >
        <craft-disclosure
          v-for="panel in railPanels"
          :key="panel.id"
          :class="{'details-panels__tab--end': panel.atRailEnd}"
          :state="
            openPanelId === panel.id && closingPanelId !== panel.id
              ? 'expanded'
              : 'collapsed'
          "
          @click.capture="rememberClick(panel.id)"
          @craft-show="onShow(panel.id)"
          @craft-hide="close(panel.id, false)"
        >
          <button
            :id="triggerId(panel.id)"
            type="button"
            class="details-panels__trigger"
            :style="
              panel.iconColor
                ? {'--_trigger-color': panel.iconColor}
                : undefined
            "
            :aria-controls="panelElementId(panel.id)"
            :data-unlisted-in-palette="panel.unlistedInPalette || undefined"
          >
            <template v-if="panel.initialIcon">
              <span class="initial-icon" aria-hidden="true">{{
                initialOf(panel.label)
              }}</span>
              <span class="sr-only">{{ panel.label }}</span>
            </template>
            <craft-icon
              v-else-if="panel.iconSvg"
              :label="panel.label"
              v-html="panel.iconSvg"
            />
            <craft-icon v-else :name="panel.icon" :label="panel.label" />
            <template v-if="panel.alert">
              <craft-badge-indicator
                class="details-panels__alert"
                aria-hidden="true"
              ></craft-badge-indicator>
              <span class="sr-only">{{ panel.alert }}</span>
            </template>
          </button>
        </craft-disclosure>
      </div>
      <craft-tooltip
        v-for="panel in railPanels"
        :key="panel.id"
        :for="triggerId(panel.id)"
        placement="left"
        invoker-relation="label"
      >
        {{ panel.label }}
      </craft-tooltip>
    </Teleport>
  </div>
</template>

<style scoped>
  .details-panels {
    display: flex;
    block-size: 100%;
  }

  .details-panels__content {
    flex: 1;
    min-inline-size: 0;

    > section {
      display: flex;
      flex-direction: column;
      block-size: 100%;
    }
  }

  .details-panels__content[hidden],
  .details-panels__content > section[hidden] {
    display: none;
  }

  .details-panels__rail {
    display: flex;
    flex-direction: column;
    gap: var(--c-spacing-xs);
    box-sizing: border-box;
    inline-size: var(--cp-rail-width);
    padding-block: calc(var(--c-spacing-md) + 2px) var(--c-spacing-md);
    /* The border comes out of the leading padding, so the tabs sit where a
       detached rail's do, on whole pixels, under the header's avatar. */
    padding-inline: calc(var(--cp-rail-padding) - 1px) var(--cp-rail-padding);
    border-inline-start: 1px solid var(--c-color-border-quiet);
    background-color: var(--c-surface-sunken);
  }

  .details-panels__rail--detached {
    padding-block-start: var(--cp-header-touch-target-offset);
    padding-inline: var(--cp-rail-padding);
    border-inline-start: none;
    background-color: transparent;
  }

  /* Centers the tabs under the header's 24px avatar. */
  @media (width < var(--breakpoint-lg)) {
    .details-panels__rail--detached {
      --_rail-padding-inline: calc(
        var(--c-spacing-md) + (24rem / 16 - var(--cp-rail-item-size)) / 2
      );
      inline-size: calc(
        var(--cp-rail-item-size) + var(--_rail-padding-inline) * 2
      );
      padding-inline: var(--_rail-padding-inline);
    }
  }

  .details-panels__trigger {
    --c-icon-size: var(--cp-chrome-icon-size);
    position: relative;
    display: grid;
    inline-size: var(--cp-rail-item-size);
    aspect-ratio: 1;
    padding: 0;
    place-items: center;
    border: 1px solid transparent;
    border-radius: var(--c-radius-md);
    background-color: transparent;
    color: var(--_trigger-color, var(--cp-chrome-icon-color));
    font-size: var(--c-text-base);
    cursor: pointer;
  }

  /* the same marker as the notification bell's */
  .details-panels__alert {
    --badge-border-width: 2px;
    position: absolute;
    inset-block-start: 2px;
    inset-inline-end: 2px;
  }

  .details-panels__alert::part(badge) {
    background-color: var(--c-color-danger-fill-loud);
  }

  /* Pinned to the bottom of the rail; the next one pinned stacks below it. */
  .details-panels__tab--end {
    margin-block-start: auto;

    & ~ .details-panels__tab--end {
      margin-block-start: 0;
    }
  }

  .details-panels__trigger :deep(craft-icon > svg) {
    fill: currentColor;
  }

  .details-panels__trigger:not([aria-expanded='true']) {
    --c-focus-outline-offset: calc(var(--c-focus-outline-width) * -1);
  }

  .details-panels__trigger:not([aria-expanded='true']):hover {
    background-color: color-mix(in srgb, currentColor, transparent 95%);
    color: var(--_trigger-color, inherit);
  }

  .details-panels__trigger:not([aria-expanded='true']):active {
    background-color: color-mix(in srgb, currentColor 12%, transparent);
  }

  .details-panels__trigger[aria-expanded='true'] {
    border-color: var(--c-color-accent-border-normal);
    background-color: var(--c-color-accent-fill-quiet);
    color: var(--c-color-accent-on-quiet);
  }

  @media (forced-colors: active) {
    .details-panels__trigger[aria-expanded='true'] {
      border-color: Highlight;
      background-color: Highlight;
      color: HighlightText;
    }
  }
</style>
