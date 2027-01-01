<script setup lang="ts">
  import {ButtonVariant, t} from '@craftcms/ui';
  import SystemInfo from '@/common/components/SystemInfo.vue';
  import MainNav from '@/common/components/MainNav.vue';
  import EditionInfo from '@/common/components/EditionInfo.vue';
  import {computed, nextTick, useTemplateRef, watch} from 'vue';
  import {useGlobalSidebar} from '@/common/composables/useGlobalSidebar';
  import {type CraftData} from '@/common/composables/useCraftData';
  import {usePage} from '@inertiajs/vue3';
  import {cpBreakpoints} from '@/common/composables/useCpBreakpoints';
  import {usePageClickOutside} from '@/common/composables/usePageClickOutside';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {useShortcut} from '@/common/shortcuts';
  import {topStackedPanel} from '@/common/slideouts/panel-stack';

  const isLarge = cpBreakpoints.greaterOrEqual('lg');

  // Mode and visibility come from the shared store rather than from props: this
  // component renders the toggle that changes them, so taking them as props too
  // would give the same state two sources of truth.
  const {sidebar, collapsed} = useGlobalSidebar();
  const shouldManageFocus = computed(() => sidebar.mode === 'floating');

  watch(
    () => sidebar.visibility,
    async (visibility) => {
      if (shouldManageFocus.value && visibility === 'visible') {
        await nextTick();
        const sidebar = document.querySelector<HTMLElement>('.cp-sidebar');
        const firstFocusable = sidebar?.querySelector<HTMLElement>(
          'button, [href], [tabindex]:not([tabindex="-1"])'
        );
        firstFocusable?.focus();
      }
    }
  );

  const {
    toggle: toggleSidebar,
    close: closeSidebar,
    icon,
    toggleButton,
  } = useGlobalSidebar();

  // Floating, it closes on a click elsewhere on the page. The header's toggle
  // counts as inside, so it doesn't close the sidebar only to reopen it.
  const nav = useTemplateRef<HTMLElement>('nav');
  usePageClickOutside(
    () => [nav.value, toggleButton.value],
    () => sidebar.mode === 'floating' && sidebar.visibility === 'visible',
    closeSidebar
  );

  const {announce} = useAnnouncer();

  /**
   * Docked, collapsing or expanding re-renders the nav's items, which drops
   * focus to the page when it was on one. Focus goes back to that element, or,
   * when it's no longer shown, such as a subnav item that moved into a flyout,
   * to the toggle in the global footer.
   */
  async function restoreNavFocus(element: HTMLElement): Promise<void> {
    await nextTick();
    await (element as HTMLElement & {updateComplete?: Promise<unknown>})
      .updateComplete;

    if (element.isConnected && element.checkVisibility()) {
      element.focus();
    } else {
      document.getElementById('global-sidebar-toggle')?.focus();
    }
  }

  // Pressed from wherever focus is, such as a field, so focus stays there and
  // the change is announced instead. Left alone while a slideout is open.
  useShortcut(
    'Mod+[Backslash]',
    () => {
      const focused = document.activeElement;
      const focusedInNav =
        sidebar.mode === 'docked' &&
        focused instanceof HTMLElement &&
        !!nav.value?.contains(focused);

      toggleSidebar();

      if (focusedInNav) {
        void restoreNavFocus(focused);
      }

      announce(
        sidebar.visibility === 'visible'
          ? t('Global navigation expanded')
          : t('Global navigation collapsed')
      );
    },
    {
      description: () => t('Collapse or expand the global navigation'),
      isAvailable: () => !topStackedPanel(),
    }
  );
</script>

<template>
  <nav
    ref="nav"
    class="cp-sidebar"
    :data-visibility="sidebar.visibility"
    :data-mode="sidebar.mode"
    :class="{
      'cp-sidebar--collapsed': collapsed,
    }"
    :inert="sidebar.mode === 'floating' && sidebar.visibility === 'hidden'"
    :aria-label="t('Primary')"
  >
    <div class="cp-sidebar__header" v-if="!isLarge">
      <SystemInfo />
      <craft-button
        id="sidebar-toggle"
        type="button"
        size="small"
        icon="xmark-large"
        :variant="ButtonVariant.Plain"
        flush="inline-end"
        @click="toggleSidebar"
        :aria-label="t('Toggle menu')"
      >
      </craft-button>
    </div>
    <div class="cp-sidebar__body cp-inner-scroller">
      <!-- Floating, the sidebar overlays the page and there's nowhere for a
        flyout to go, so every branch expands in place instead. -->
      <MainNav
        :icon-only="collapsed"
        :mode="sidebar.mode === 'floating' ? 'inline' : 'trail'"
      />
    </div>
  </nav>
</template>

<style scoped lang="scss">
  .cp-sidebar {
    z-index: var(--cp-sidebar-z-index);
    height: 100dvh;
    width: var(--cp-sidebar-width);
    display: flex;
    flex-direction: column;
    inset-block-start: 0;
    flex: 0 0 auto;
    overflow: clip;
  }

  .cp-sidebar[data-mode='docked'] {
    --badge-border-color: var(--c-surface-page);
    height: 100%;
    transform: none;

    .cp-sidebar__body {
      padding-inline: var(--cp-sidebar-padding);
    }
  }

  .cp-sidebar[data-mode='floating'] {
    z-index: var(--c-layer-overlay);
    position: fixed;
    inset-block-start: 0;
    inset-block-end: 0;
    inset-inline-start: 0;
    inset-inline-end: auto;
    border-start-end-radius: var(--c-radius-md);
    border-end-end-radius: var(--c-radius-md);
    transform: translateX(0);
    width: clamp(calc(240rem / 16), 60dvw, calc(320rem / 16));
    transition:
      transform 200ms cubic-bezier(0, 0.55, 0.45, 1),
      visibility 0s;
    background-color: var(--c-surface-overlay);
    box-shadow: var(--c-shadow-overlay);
  }

  /* Only a floating sidebar leaves; a docked one narrows to the icon rail.
     It slides out past its own edge, then hides once it's gone, so its
     shadow doesn't reach back into the page. */
  .cp-sidebar[data-mode='floating'][data-visibility='hidden'] {
    visibility: hidden;
    transform: translateX(-100%);
    transition:
      transform 200ms cubic-bezier(0, 0.55, 0.45, 1),
      visibility 0s 200ms;

    &:dir(rtl) {
      transform: translateX(100%);
    }
  }

  .cp-sidebar--collapsed {
    width: var(--cp-sidebar-collapsed-width);
  }

  /* The queue indicator renders its nav item in its own shadow root, so it
     takes these through inheritance. */
  .cp-sidebar :deep(:is(craft-nav-item, cp-queue-indicator)) {
    --c-nav-item-size: var(--cp-rail-item-size);
    --c-icon-size: calc(12rem / 16);
    --c-nav-item-icon-color: var(--cp-chrome-icon-color);
    --c-nav-item-color: var(--cp-chrome-text-color);
  }

  .cp-sidebar__header {
    display: flex;
    justify-content: space-between;
    padding: var(--c-spacing-md);
    flex: 0 0 auto;
  }

  .cp-sidebar__body {
    padding-block: var(--c-spacing-md);
    /* Centers the first item on the content's header bar. */
    padding-block-start: var(--cp-header-touch-target-offset);
    padding-inline: var(--c-spacing-md);
    flex: 1 1 auto;
    min-height: 0;
  }

  /* Floating, there's no rail beside it to level with. */
  @media (width < var(--breakpoint-lg)) {
    .cp-sidebar__body {
      padding-block-start: calc(var(--c-spacing-md) + 2px);
    }
  }
</style>
