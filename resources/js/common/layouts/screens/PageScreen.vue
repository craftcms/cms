<script setup lang="ts">
  /**
   * The full-page CP shell, reached through `AppLayout`, which picks between
   * this and `SlideoutScreen`. Both implement `ScreenSlots`/`ScreenProps`.
   *
   * The outer chrome is fixed; the main region belongs to `page-main`, whose
   * fallback is the inner chrome (page header, error summary, content/details
   * columns). Pages fill that inner chrome through slots and `LayoutSlot`s.
   * The regions themselves live in `./page/`; this component lays them out and
   * forwards each one its slots.
   *
   * Below the `lg` breakpoint the document scrolls. From it up, the shell is
   * as tall as the viewport, and the content panel's columns scroll on their
   * own, between the header bar and the global footer.
   */
  import {
    computed,
    defineAsyncComponent,
    onBeforeUnmount,
    onMounted,
    provide,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
    watchEffect,
  } from 'vue';
  import {Head, usePage} from '@inertiajs/vue3';
  import {Garnish} from '@craftcms/garnish';
  import {useCpBreakpoints} from '@/common/composables/useCpBreakpoints';
  import {useElementBounding, useElementSize} from '@vueuse/core';
  import {useDebugBarHeight} from '@/common/composables/useDebugBarHeight';
  import {useDetailsOverlay} from '@/common/composables/useDetailsOverlay';
  import CalloutReadOnly from '@/common/components/CalloutReadOnly.vue';
  import CpAlerts from '@/common/components/CpAlerts.vue';
  import CpSidebar from '@/common/components/CpSidebar.vue';
  import GlobalSidebarToggle from '@/common/components/GlobalSidebarToggle.vue';
  import GlobalFooterStatus from '@/common/components/GlobalFooterStatus.vue';
  import AssistantHistoryButton from '@/modules/ai/assistant/AssistantHistoryButton.vue';
  import AssistantToggle from '@/modules/ai/assistant/AssistantToggle.vue';
  import {useConversations} from '@/modules/ai/assistant/history';
  import CpTopBar from '@/common/components/CpHeaderBar.vue';
  import LayoutSlotOutlet from '@/common/components/LayoutSlotOutlet.vue';
  import type {BreadcrumbItem} from '@/common/components/Breadcrumbs.vue';
  import ErrorSummary from '@/common/form/ErrorSummary.vue';
  import {useActionRedirect} from '@/common/composables/useActionRedirect';
  import {useAppendHtml} from '@/common/composables/useAppendHtml';
  import {useFieldHighlight} from '@/common/composables/useFieldHighlight';
  import {provideLayoutSlotRegistry} from '@/common/composables/layoutSlots';
  import {
    provideScreenContext,
    ScreenContentWidthKey,
    ScreenDetailsOverlayKey,
    ScreenDetailsRailKey,
    ScreenShellKey,
  } from '@/common/composables/screen';
  import {
    withNavCrumbMenus,
    withoutLoneCurrentCrumb,
    withSubnavCrumbs,
  } from '@/common/composables/subnavCrumbs';
  import useCraftData from '@/common/composables/useCraftData';
  import type {FormSaveOptions} from '@/common/types';
  import PassthroughScreen from './PassthroughScreen.vue';
  import ContentDetailsAside from './page/ContentDetailsAside.vue';
  import ContentFooter from './page/ContentFooter.vue';
  import ContentHeader from './page/ContentHeader.vue';
  import ContentToolbar from './page/ContentToolbar.vue';
  import ScreenOverlays from './page/ScreenOverlays.vue';
  import ScreenSkipLinks from './page/ScreenSkipLinks.vue';
  import {t} from '@craftcms/ui/utilities/translate';
  import {
    ScreenPanelsKey,
    screenPanels,
  } from '@/common/composables/screenPanels';
  import {useVisibleViewport} from '@/common/composables/useVisibleViewport';
  import {useDetailsResizer} from './page/useDetailsResizer';
  import type {ScreenProps, ScreenSlots} from './types';
  import {useScreenRegions} from './useScreenRegions';
  import {DEFAULT_FORM_ACTIONS} from './formActionItems';
  import CpContainer from '@/common/components/CpContainer.vue';
  import {navItemActions} from '@/common/composables/navActions';
  import SecondaryNav from '@/common/components/SecondaryNav.vue';

  // Loaded on its own: the palette reaches the slideouts (through element
  // action menus), which reach this screen, so a static import would make a
  // cycle — one that deadlocks a test mocking the slideouts module.
  const CommandPalette = defineAsyncComponent(
    () => import('@/modules/command-palette/components/CommandPalette.vue')
  );

  const emit = defineEmits<{
    (e: 'save', options?: FormSaveOptions): void;
  }>();

  const props = withDefaults(defineProps<ScreenProps>(), {
    form: null,
    defaultFormActions: () => DEFAULT_FORM_ACTIONS,
    formAdditionalButtons: () => [],
    contentMaxWidth: false,
    headerRule: false,
    plainDetails: false,
    fixedDetailsWidth: false,
    fillViewport: false,
  });

  const slots = defineSlots<ScreenSlots>();

  // Slot presence isn't reactive, so the region checks here are functions the
  // template calls on each render rather than computeds, which would keep the
  // first answer.
  const registry = provideLayoutSlotRegistry();
  const regions = useScreenRegions(slots, registry, screenPanels);
  provideScreenContext('page');

  // Deep links like `#form-maintenanceMode` point at a field on a long form.
  useFieldHighlight();

  // An inline `<AppLayout>` inside this shell renders transparently rather
  // than stacking a second one.
  provide(ScreenShellKey, PassthroughScreen);

  const page = usePage<{
    title: string;
    readOnly?: boolean;
    showReadOnlyNotice?: boolean;
    primaryAction?: string | null;
    crumbs?: Array<BreadcrumbItem> | null;
    subnav?: Array<CraftCms.Cms.Cp.Data.NavItem>;
  }>();

  // Page chrome from props and shared page data.
  const pageTitle = computed(() => props.title?.trim() ?? page.props.title);
  // A page that knows its own nav — an index listing its sources — sets it
  // through `useAppLayout`; everything else takes the server's page prop.
  const subnav = computed(() => props.subnav ?? page.props.subnav ?? []);

  // The secondary nav's trail joins the crumbs, so location reads the same
  // with or without the nav on screen, and each level brings its switcher. The
  // server's own switchers take their menus from the main nav, so a source's
  // switcher is the same on its index and on the pages beneath it.
  const {nav, siteCrumb, currentUser} = useCraftData();

  // Loaded once they're shown, so the chat's modules, which open slideouts,
  // aren't imported by every screen, slideouts included.
  const AssistantPopover = defineAsyncComponent(
    () => import('@/modules/ai/assistant/AssistantPopover.vue')
  );
  const {conversations: chatHistory} = useConversations();
  /** Whether the footer has the chat history menu, after Ask AI. */
  const hasChatHistory = computed(() => chatHistory.value.length > 0);

  const AssistantMinimizedChats = defineAsyncComponent(
    () => import('@/modules/ai/assistant/AssistantMinimizedChats.vue')
  );

  /** Whether the user can use the AI assistant. */
  const assistantEnabled = computed(
    () => currentUser.value?.aiAssistant ?? false
  );
  const crumbs = computed<Array<BreadcrumbItem> | null>(() => {
    const merged = withSubnavCrumbs(
      withNavCrumbMenus(page.props.crumbs ?? [], nav.value ?? [], page.url),
      subnav.value
    );

    // The site leads the trail on every screen, not just the ones that know
    // they're site-specific: which site you're editing frames everything
    // below it. Only present on a multi-site install.
    //
    // A screen that writes its own stands down the shared one — an element
    // editor's lists just the sites that element propagates to, which is the
    // better answer there.
    const ownsSiteCrumb = merged.some((crumb) => crumb.id === 'site-crumb');
    const trail = withoutLoneCurrentCrumb(
      siteCrumb.value && !ownsSiteCrumb ? [siteCrumb.value, ...merged] : merged,
      page.url
    );

    return trail.length > 0 ? trail : null;
  });
  const readOnly = computed(
    () => !props.handlesReadOnly && Boolean(page.props.readOnly)
  );

  const hasContextMenu = () => regions.has('context-menu');
  const hasNotices = () => regions.has('content-notices');
  // Hidden rather than removed while empty, so its outlets stay in the DOM for
  // page content to teleport into.
  const hasToolbar = () =>
    regions.has('content-toolbar') ||
    regions.has('content-toolbar-meta') ||
    regions.has('content-toolbar-actions');
  // Hidden while it has nothing to show, such as an untitled nested entry's
  // edit page, so its padding doesn't leave a gap above the content.
  const hasHeader = () =>
    Boolean(pageTitle.value) ||
    regions.has('title') ||
    regions.has('content-actions');
  provide(ScreenPanelsKey, screenPanels);
  const hasTabs = () => regions.has('content-tabs');
  const hasPageHeader = () => regions.has('page-header');
  // Decided here rather than inside `ContentFooter`, so the sticky wrapper
  // around it and the notices can be hidden together rather than left
  // standing empty.
  const hasFooter = () =>
    !props.hideFooter &&
    (Boolean(props.form) ||
      Boolean(props.fullPageForm) ||
      regions.has('content-footer') ||
      regions.has('footer-meta') ||
      regions.has('additional-buttons'));
  const contentConstrained = computed(() => Boolean(props.contentMaxWidth));
  const contentMainStyle = computed(() =>
    typeof props.contentMaxWidth === 'string'
      ? {'--cp-content-max-width': props.contentMaxWidth}
      : undefined
  );
  const hasSidebar = () =>
    regions.has('content-sidebar') ||
    regions.has('subnav-actions') ||
    (props.subnavActions?.length ?? 0) > 0 ||
    subnav.value.length > 0;

  // The details pane stops short of Laravel Debugbar.
  const debugBarHeight = useDebugBarHeight();
  const globalFooter = useTemplateRef<HTMLElement>('globalFooter');
  const {height: globalFooterHeight} = useElementSize(globalFooter, undefined, {
    box: 'border-box',
  });
  // Messages render outside the page, so they get the footer's height from the
  // root, where nothing else picks it up.
  watchEffect(() => {
    document.documentElement.style.setProperty(
      '--cp-messages-footer-offset',
      `${globalFooterHeight.value}px`
    );
  });
  onBeforeUnmount(() => {
    document.documentElement.style.removeProperty(
      '--cp-messages-footer-offset'
    );
  });
  // From `lg` up the document doesn't scroll: the content column does, or the
  // panel itself when a page takes over `page-main`. Garnish's menus and HUDs
  // and legacy element indexes listen to whichever that is. Set as each one
  // renders, before the page's own scripts start up and look for it.
  const isLarge = useCpBreakpoints().greaterOrEqual('lg');
  const panelElement = shallowRef<HTMLElement | null>(null);
  const contentMainElement = shallowRef<HTMLElement | null>(null);

  function setScrollContainer(container: HTMLElement | Window): void {
    Garnish.scrollContainer = container;

    // Legacy Garnish, which legacy Craft scripts use, keeps its own.
    const legacyGarnish = window.Garnish as
      | {$scrollContainer?: JQuery<HTMLElement | Window>}
      | undefined;

    if (legacyGarnish && window.jQuery) {
      legacyGarnish.$scrollContainer = window.jQuery(container);
    }
  }

  watch(
    [isLarge, panelElement, contentMainElement],
    () =>
      setScrollContainer(
        (isLarge.value && (contentMainElement.value ?? panelElement.value)) ||
          window
      ),
    {flush: 'sync', immediate: true}
  );
  onBeforeUnmount(() => setScrollContainer(window));

  const contentLayout = useTemplateRef<HTMLElement>('contentLayout');
  const {width: contentLayoutWidth} = useElementSize(contentLayout);
  // Where the details column sits in the viewport: how far down it starts until
  // the pane sticks, and how much room its end leaves at the bottom once the
  // page is scrolled to it. The pane is sized to fit between the two.
  // The `aside`, which spans the row, rather than the pane's own contents,
  // whose height follows from this.
  const detailsAside =
    useTemplateRef<InstanceType<typeof ContentDetailsAside>>('detailsAside');
  const {
    top: detailsColumnTop,
    bottom: detailsColumnBottom,
    update: updateDetailsBounds,
  } = useElementBounding(() => detailsAside.value?.$el);
  // What's on screen of the viewport, which an on-screen keyboard shrinks, so
  // the pane stays above it rather than running underneath.
  const visibleViewport = useVisibleViewport();
  watch([visibleViewport.top, visibleViewport.height], () =>
    updateDetailsBounds()
  );

  const pageScreenStyle = computed(() => ({
    '--cp-visible-viewport-top': `${visibleViewport.top.value}px`,
    '--cp-visible-viewport-height': `${visibleViewport.height.value}px`,
    '--cp-details-offset': `${Math.max(
      0,
      detailsColumnTop.value - visibleViewport.top.value
    )}px`,
    '--cp-details-end-gap': `${Math.max(
      0,
      visibleViewport.top.value +
        visibleViewport.height.value -
        (debugBarHeight.value ?? 0) -
        detailsColumnBottom.value
    )}px`,
    ...(debugBarHeight.value === null
      ? {}
      : {'--cp-debug-bar-height': `${debugBarHeight.value}px`}),
  }));

  // Lets content decide when it's cramped — the element details panels fold away
  // below a certain width.
  provide(ScreenContentWidthKey, contentLayoutWidth);
  const detailsOverlaid = useDetailsOverlay(
    () => contentLayout.value,
    contentLayoutWidth
  );
  provide(ScreenDetailsOverlayKey, detailsOverlaid);
  // The details rail renders beside the panel.
  provide(ScreenDetailsRailKey, '#cp-details-rail');

  // Details that open once the page is showing, such as the dashboard's widget
  // settings, slide in; a page that loads with them doesn't.
  const detailsEntering = ref(false);
  let screenMounted = false;
  onMounted(() => (screenMounted = true));
  watch(
    () => regions.hasDetails(),
    (hasDetails) => {
      detailsEntering.value = hasDetails && screenMounted;
    }
  );

  const detailsResizer = useDetailsResizer({
    column: () => detailsAside.value?.column(),
    layoutWidth: contentLayoutWidth,
    hasSidebar,
    overlaid: detailsOverlaid,
  });

  function save(options?: FormSaveOptions) {
    emit('save', options);
  }

  /**
   * A Vue page drives saving through its Inertia form, so the native submit is
   * cancelled. A bridged legacy screen has no such form: it posts to the
   * current URL, and the hidden `action` input in its own content names the
   * controller action — the same contract Craft 5's page form used.
   */
  function onSubmit(event: Event): void {
    if (props.form) {
      event.preventDefault();
      save();
    }
  }

  useAppendHtml();

  // Bridge `@craftcms/ui` action redirects into Inertia SPA visits.
  useActionRedirect();
</script>

<template>
  <Head :title="pageTitle" />
  <ScreenSkipLinks
    :has-sidebar="hasSidebar()"
    :additional-skip-links="additionalSkipLinks"
  />
  <div
    :class="{'page-screen': true, 'page-screen--fill-viewport': fillViewport}"
    :style="pageScreenStyle"
  >
    <div class="page-screen__header">
      <CpAlerts />
      <CpTopBar :crumbs="crumbs" :has-context-menu="hasContextMenu()" />
    </div>
    <div class="cp">
      <div class="cp__sidebar">
        <!-- No props: the sidebar reads the shared store directly, and renders
        the toggle that writes to it. -->
        <CpSidebar />
      </div>
      <div class="cp__main">
        <div class="cp-page">
          <div class="cp-page__header"></div>
          <div class="cp-page__main">
            <div
              class="cp-body"
              :class="{
                'cp-body--sidebar': hasSidebar(),
                'cp-body--details': regions.hasDetails(),
              }"
            >
              <!-- Wraps the `page-main` slot, so a page that takes it over still
              sits in the panel. -->
              <div
                :ref="(el) => (panelElement = el as HTMLElement | null)"
                class="cp-body__panel"
                scroll-region
              >
                <slot name="page-main">
                  <!-- `#main` is what legacy `Craft.cp.$main` looks for. The landmark is `#content-main`, so the
                  secondary nav and details beside it are landmarks of their own. -->
                  <div id="main">
                    <form
                      method="post"
                      accept-charset="UTF-8"
                      novalidate
                      :id="legacyIds ? 'main-form' : undefined"
                      @submit="onSubmit"
                      class="cp-main"
                    >
                      <div
                        ref="contentLayout"
                        :id="legacyIds ? 'page-container' : undefined"
                        class="cp-content"
                        :class="{
                          'cp-content--sidebar': hasSidebar(),
                          'cp-content--details': regions.hasDetails(),
                          'cp-content--plain-details': plainDetails,
                          'cp-content--fixed-details': fixedDetailsWidth,
                          'cp-content--details-folded':
                            screenPanels.panels.value.length > 0 &&
                            screenPanels.openPanelId.value === null,
                        }"
                        :style="
                          fixedDetailsWidth
                            ? undefined
                            : detailsResizer.style.value
                        "
                      >
                        <!-- Spans the secondary nav and the content, above both. -->
                        <div
                          v-show="hasPageHeader()"
                          class="cp-content__header"
                        >
                          <LayoutSlotOutlet name="page-header">
                            <slot name="page-header"></slot>
                          </LayoutSlotOutlet>
                        </div>
                        <div
                          v-show="hasSidebar()"
                          id="content-sidebar"
                          scroll-region
                          tabindex="-1"
                          class="cp-content__sidebar"
                        >
                          <LayoutSlotOutlet name="content-sidebar">
                            <slot name="content-sidebar">
                              <!-- The subnav-actions outlet lives inside this fallback, so a page can
                              teleport `content-sidebar` or `subnav-actions`, never both. -->
                              <SecondaryNav
                                :items="navItemActions(subnav, true)"
                                :actions="subnavActions"
                              >
                                <template
                                  v-if="regions.has('subnav-actions')"
                                  #actions
                                >
                                  <LayoutSlotOutlet name="subnav-actions">
                                    <slot name="subnav-actions"></slot>
                                  </LayoutSlotOutlet>
                                </template>
                              </SecondaryNav>
                            </slot>
                          </LayoutSlotOutlet>
                        </div>

                        <main
                          :ref="
                            (el) =>
                              (contentMainElement = el as HTMLElement | null)
                          "
                          id="content-main"
                          scroll-region
                          tabindex="-1"
                          class="cp-content__main"
                          :style="contentMainStyle"
                        >
                          <LayoutSlotOutlet name="error-summary">
                            <slot name="error-summary">
                              <ErrorSummary
                                v-if="form && form.hasErrors"
                                :errors="form.errors"
                              />
                            </slot>
                          </LayoutSlotOutlet>
                          <CalloutReadOnly
                            v-if="
                              readOnly &&
                              page.props.showReadOnlyNotice !== false
                            "
                          />
                          <div
                            :class="{
                              'cp-content-view': true,
                              'cp-content-view--constrained':
                                contentConstrained,
                              'cp-content-view--no-toolbar': !hasToolbar(),
                            }"
                          >
                            <slot name="content-toolbar">
                              <ContentToolbar
                                v-show="hasToolbar()"
                                class="mb-(--cp-content-block-start)"
                                :legacy-ids="legacyIds"
                              >
                                <template #meta>
                                  <slot name="content-toolbar-meta"></slot>
                                </template>
                                <template #actions>
                                  <slot name="content-toolbar-actions"></slot>
                                </template>
                              </ContentToolbar>
                            </slot>

                            <slot name="content-header">
                              <ContentHeader
                                v-show="hasHeader()"
                                :ruled="headerRule"
                              >
                                <template #title>
                                  <slot name="title">
                                    <h1 class="cp-h1">{{ pageTitle }}</h1>
                                  </slot>
                                </template>
                                <template #actions>
                                  <slot name="content-actions"></slot>
                                </template>
                              </ContentHeader>
                            </slot>

                            <CpContainer v-show="hasTabs()">
                              <div class="pt-md pb-lg">
                                <LayoutSlotOutlet name="content-tabs">
                                  <slot name="content-tabs"></slot>
                                </LayoutSlotOutlet>
                              </div>
                            </CpContainer>
                            <!-- `#content` is how the legacy element editor finds its form
                            host: `$('#content').find('craft-entry-field-layout-form')`.
                            Without it `formHost` is undefined and every field-layout
                            refresh throws, which stopped a nested element — an address,
                            say — from ever being added on a bridged screen. -->
                            <div v-if="legacyIds" id="content" class="contents">
                              <slot></slot>
                            </div>
                            <slot v-else></slot>
                          </div>
                          <!-- Outside the content view, so its rule spans the pane even when
                          the view is constrained; the row itself keeps to the content's
                          column through `contained`. -->
                          <div
                            v-show="hasNotices() || hasFooter()"
                            class="sticky bottom-0 z-sticky bg-default/70 backdrop-blur-md mt-lg"
                          >
                            <!-- `#content-notice` is where legacy `Craft.cp.$noticeContainer`
                            puts its notices, the legacy element editor's included. -->
                            <div
                              v-show="hasNotices()"
                              id="content-notice"
                              class="cp-content__notices"
                              role="status"
                            >
                              <LayoutSlotOutlet name="content-notices">
                                <slot name="content-notices"></slot>
                              </LayoutSlotOutlet>
                            </div>
                            <div class="cp-content__footer">
                              <ContentFooter
                                v-show="hasFooter()"
                                :read-only="readOnly"
                                :form="form"
                                :default-form-actions="defaultFormActions"
                                :form-actions="formActions"
                                :form-additional-actions="formAdditionalActions"
                                :form-additional-buttons="formAdditionalButtons"
                                :full-page-form="fullPageForm"
                                :submit-button-label="submitButtonLabel"
                                :primary-action-html="page.props.primaryAction"
                                :save-disabled="saveDisabled"
                                :contained="contentConstrained"
                                @save="save"
                              >
                                <template
                                  v-for="name in regions.footerSlots()"
                                  :key="name"
                                  #[name]
                                >
                                  <slot :name="name"></slot>
                                </template>
                              </ContentFooter>
                            </div>
                          </div>
                        </main>
                        <!-- Paired ids for the legacy editor's `$('#details .details')`. -->
                        <ContentDetailsAside
                          ref="detailsAside"
                          v-show="regions.hasDetails()"
                          :class="{
                            'cp-content__details--entering': detailsEntering,
                          }"
                          @animationend.self="detailsEntering = false"
                          :panels="screenPanels"
                          :resizer="detailsResizer"
                          :details-content-is-panel="
                            regions.detailsContentIsPanel()
                          "
                          :legacy-ids="legacyIds"
                        >
                          <template #details>
                            <slot name="content-details"></slot>
                          </template>
                        </ContentDetailsAside>
                      </div>
                    </form>
                  </div>
                </slot>
              </div>
              <!-- Holds only the buttons that open each panel, which DetailsPanels teleports in. The panels
                themselves are in the details aside. -->
              <nav
                v-show="regions.hasDetails()"
                id="cp-details-rail"
                class="cp-details-rail"
                :aria-label="t('Panels')"
              ></nav>
            </div>
          </div>

          <footer class="cp-page__footer">
            <LayoutSlotOutlet name="page-footer">
              <CpContainer>
                <slot name="page-footer"></slot>
              </CpContainer>
            </LayoutSlotOutlet>
          </footer>
        </div>
      </div>
      <AssistantPopover v-if="assistantEnabled" />
    </div>
    <div
      ref="globalFooter"
      class="cp-global-footer"
      :class="{
        'cp-global-footer--history': assistantEnabled && hasChatHistory,
      }"
    >
      <div class="cp-global-footer__start">
        <GlobalSidebarToggle />
        <span class="cp-global-footer__separator" aria-hidden="true"></span>
      </div>
      <GlobalFooterStatus v-if="isLarge" />
      <!-- Only while the footer shows; the header bar has Ask AI otherwise. -->
      <div v-if="assistantEnabled && isLarge" class="cp-global-footer__end">
        <AssistantMinimizedChats />
        <AssistantToggle labelled />
        <AssistantHistoryButton v-if="hasChatHistory" />
      </div>
    </div>
  </div>

  <ScreenOverlays :debug="debug" />
  <CommandPalette />
</template>

<style scoped lang="postcss">
  /**
Shell
 */
  /* The top bar keeps its height and the shell takes at least the rest. Docked,
     the sidebar's own height does this; floating, nothing else would.
     `--cp-content-block-start` is the space below the content toolbar, or
     above the content without one, and below the content either way: none up
     to a 960px viewport, 16px from 2240px. */
  .page-screen {
    --cp-content-block-start: clamp(
      0px,
      1.25vw - var(--c-spacing-md) * 1.5,
      var(--c-spacing-lg)
    );
    display: flex;
    flex-direction: column;
    min-height: calc(100dvh - var(--cp-debug-bar-height, 0px));

    /* The viewport's height exactly, so the panel's columns scroll rather
       than the document. */
    @media (width >= var(--breakpoint-lg)) {
      height: calc(100dvh - var(--cp-debug-bar-height, 0px));
      min-height: 0;
      /* No page scrollbar to keep clear of. */
      --cp-scrollbar-width: 0px;
    }
  }

  .page-screen__header {
    flex: none;
  }

  /* Below the panel, as the header bar is above it, wherever there's room. */
  .cp-global-footer {
    display: none;

    @media (width >= var(--breakpoint-lg)) {
      display: grid;
      /* The version follows the sidebar toggle, as far from it as the badges
         after it are from each other. It and its badges keep their room, and
         the assistant's buttons take what's left, the minimized chats
         scrolling within it. */
      grid-template-columns: max-content max-content minmax(0, 1fr);
      column-gap: var(--c-spacing-md);
      align-items: center;
      flex: none;
      box-sizing: border-box;
      /* As tall as the header bar. */
      block-size: var(--cp-rail-width);
      padding-inline-end: var(--c-spacing-md);
      background-color: var(--c-surface-page);
    }
  }

  .cp-global-footer__start {
    display: flex;
    align-items: center;
    /* Puts the sidebar toggle's icon, pulled out to its edge, under the
       sidebar's own icons, each centered in a rail item. An icon's box is
       1.25 times its size across. */
    padding-inline: calc(
        var(--cp-sidebar-padding) +
          (var(--cp-rail-item-size) - var(--cp-chrome-icon-size) * 1.25) / 2
      )
      0;
  }

  /* As slideouts' is between their actions. As far from the toggle's label,
     past its padding and border, as from the version after it. */
  .cp-global-footer__separator {
    inline-size: 1px;
    block-size: 1rem;
    margin-inline-start: calc(var(--c-spacing-md) - var(--c-spacing-sm) - 1px);
    background: var(--c-color-border-quiet);
  }

  /* The assistant's chats, with Ask AI and the chat history menu at the end,
     spaced only by their padding. */
  .cp-global-footer__end {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    min-inline-size: 0;
  }

  /* With the chat history menu at the end, the footer's end padding centers
     its button where the avatar is, in a cell as wide as the details rail. */
  .cp-global-footer--history {
    padding-inline-end: calc(
      (var(--cp-rail-width) - var(--c-size-control-sm)) / 2
    );
  }

  .cp {
    flex: 1;
    min-height: 0;
    display: grid;
    padding-inline-end: var(--cp-scrollbar-width, 0px);
    /* The floating sidebar's row stays empty, so the main row takes the room. */
    grid-template-rows: auto 1fr;
    background-color: var(--c-surface-page);

    @media (width >= var(--breakpoint-lg)) {
      /* No taller than the room it has, however long the sidebar's nav is:
         that scrolls inside the sidebar. */
      grid-template-rows: minmax(0, 1fr);
      grid-template-columns: auto minmax(0, 1fr);
    }
  }

  .cp__main {
    container: cp-shell / inline-size;
    min-height: 0;
  }

  /* No taller than the viewport, either. */
  .page-screen--fill-viewport {
    height: calc(100dvh - var(--cp-debug-bar-height, 0px));

    .cp {
      display: flex;
      min-height: 0;
    }

    .cp__main {
      flex: 1;
      min-width: 0;
    }
  }

  /**
Page
 */
  .cp-page {
    height: 100%;
    display: grid;
    grid-template-rows: auto minmax(0, 1fr) auto;
  }

  .cp-page__footer {
    position: sticky;
    inset-block-end: 0;
  }

  /**
Body: the inset panel holding `page-main`, and the details rail beside it
 */
  .cp-body {
    height: 100%;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    padding-block: 0 var(--cp-body-inset);

    /* The panel sits right on the global footer, and is no taller than the
       room between it and the header bar. */
    @media (width >= var(--breakpoint-lg)) {
      grid-template-rows: minmax(0, 1fr);
      padding-block-end: 0;
    }
  }

  .cp-body__panel {
    margin-inline: var(--cp-body-inset);
    background-color: var(--c-surface-default);
    border-radius: var(--c-radius-xl);
    /* A ring rather than a border, so the panel's content starts at its edge. */
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-xs),
      var(--c-shadow-lg);
    overflow: clip;

    /* What `page-main` puts in it scrolls inside it. The panel's own columns
       fill it, and scroll on their own. */
    @media (width >= var(--breakpoint-lg)) {
      position: relative;
      overflow: auto;
    }
  }

  /* The details rail stands in for the trailing inset. */
  .cp-body--details .cp-body__panel {
    margin-inline-end: 0;
  }

  /* As the docked sidebar does for the leading one, so a collapsed sidebar
     reads as a rail as wide as the details rail. */
  @media (width >= var(--breakpoint-lg)) {
    .cp-body__panel {
      margin-inline-start: 0;
    }
  }

  #main,
  .cp-main {
    height: 100%;
  }

  .cp-details-rail {
    position: sticky;
    /* Sticky makes the rail a stacking context, so its tab tooltips can only
       clear the details pane beside it if the rail does too. */
    z-index: var(--c-layer-sticky);
    inset-block-start: 0;
    align-self: start;
    border-block-start: 1px solid transparent;
  }

  /**
Content: the secondary nav, content, and details panes
 */
  .cp-content {
    /* Sizes the details pane's `cqi` caps to the panel, not the details rail beside it. */
    container: cp-content / inline-size;
    /* A floor rather than a height: a definite height makes Chrome lay out the
       whole page again on each change to the content, such as a keystroke. */
    min-height: 100%;
    max-width: 100vw;
    display: grid;
    /* Three columns at every width; the nav spans them while it's stacked above
       the content, and an area nothing occupies collapses to nothing. */
    grid-template-areas:
      'header header header'
      'sidebar sidebar sidebar'
      '. main details';
    /* The header's and nav's rows, empty or not, keep to their content; the
       rest goes below. */
    grid-template-rows: auto auto 1fr;
    grid-template-columns:
      auto
      minmax(var(--cp-content-main-min), 1fr)
      var(--cp-content-details-track);
    /* Zero until a panel claims the column. */
    --cp-content-details-track: 0;
    /* Flipped by the fold queries below; `useDetailsOverlay` reads it back. */
    --cp-details-overlay: 0;
    /* The column is an inline-size container, so it can't size to its contents:
       every state needs a definite width. The resizer overrides this inline. */
    --cp-content-details-width: min(90vw, calc(400rem / 16));
    /* How far the panel gives before it folds to the rail instead. */
    --cp-content-details-min: calc(280rem / 16);
    /* A floor only matters against a panel; the fold queries drop it back to
       nothing once the panel is overlaying rather than sharing the row. */
    --cp-content-main-min: 0px;

    /* As tall as the panel, with its columns scrolling inside it. */
    @media (width >= var(--breakpoint-lg)) {
      height: 100%;
      grid-template-areas:
        'header header header'
        'sidebar main details';
      grid-template-rows: auto minmax(0, 1fr);
    }
  }

  /* Kept out of `.cp-content`'s nesting so the fold queries below, which match
     on one class, can still drop these. */
  .cp-content--details {
    --cp-content-main-min: calc(600rem / 16);
    /* The panel's width while it shares the row. A range, so the column gives
       ground as the page narrows rather than pushing the content past its floor. */
    --cp-content-details-track: minmax(
      var(--cp-content-details-min),
      var(--cp-content-details-width)
    );
  }

  .cp-content--sidebar.cp-content--details {
    /* Less of it to go round with the secondary nav taking a share too. */
    --cp-content-details-max: 40cqi;
  }

  /* Repeats `.cp-content` to outweigh the narrow-width fold rules below. */
  .cp-content.cp-content--details.cp-content--details-folded {
    /* Definite widths, not `max-content` — see the container note above. The
       track goes with it, or its range would keep reserving the minimum. */
    --cp-content-details-width: 0px !important;
    --cp-content-details-track: 0px !important;
    /* Nothing to drag a width against while it's folded to the rail. */
    --resize-handle-display: none;

    .cp-content__details {
      --cp-details-edge-shadow: none;
      border-inline-start: none;
      box-shadow: none;
    }
  }

  .cp-content__header {
    grid-area: header;
    box-sizing: border-box;
    display: grid;
    align-content: center;
    min-block-size: calc(var(--cp-header-height) + 1px);
    padding-block: var(--c-spacing-sm);
    padding-inline: var(--cp-container-padding);
    border-block-end: 1px solid var(--c-color-border-quiet);
  }

  .cp-content__sidebar {
    grid-area: sidebar;

    /* Only beside the content; collapsed to a menu above it, there's nothing
       to divide it from. */
    @media (width >= var(--breakpoint-lg)) {
      border-inline-end: 1px solid var(--c-color-border-quiet);
      position: relative;
      overflow-y: auto;
    }
  }

  .cp-content--sidebar .cp-content__sidebar {
    padding: var(--c-spacing-md);

    @media (width >= var(--breakpoint-lg)) {
      inline-size: calc(var(--cp-sidebar-width) + 1px);
    }

    /* Only stacked above the content; beside it, the panel's own border
       already closes it off. */
    @media (width < var(--breakpoint-lg)) {
      border-block-end: 1px solid var(--c-color-border-quiet);
    }
  }

  .cp-content__main {
    grid-area: main;
    overflow: clip;

    /* Scrolls both ways, edge to edge, so a table wider than the pane scrolls
       with it rather than in a box of its own; tables read
       `--cp-table-overflow-x` for that. Positioned, so what's absolutely
       positioned inside it, such as visually hidden text, scrolls with it
       rather than stretching the document. */
    @media (width >= var(--breakpoint-lg)) {
      position: relative;
      overflow: auto;
      --cp-table-overflow-x: visible;
      /* The content takes the room it doesn't fill, so the footer below it
         sits at the bottom of the pane. */
      display: flex;
      flex-direction: column;

      /* Full width, as a block would be, which its auto margins would
         otherwise shrink to fit its content when it's constrained. */
      & > .cp-content-view {
        flex: 1 0 auto;
        inline-size: 100%;
      }
    }

    /* For the gutters below. Its track is a definite `minmax(…, 1fr)`, so
       containment can't collapse it. */
    container: cp-content-main / inline-size;
    /* Fields here are further apart than elsewhere, such as in slideouts,
       the details pane and the content sidebar. */
    --c-field-group-gap: calc(var(--c-spacing) * 6);
  }

  /* The main column's gutters grow with it: 16px up to 400px, 32px at
     800px, 48px from 1200px. Resolved on its children, so `cqi` is the
     column's and not the content view's (a container of its own, and
     narrower when constrained), and everything in the column inherits the
     same pixels. */
  .cp-content__main > :deep(*) {
    --cp-content-inline-padding: clamp(
      var(--c-spacing-lg),
      4cqi,
      calc(var(--c-spacing-lg) * 3)
    );
    --cp-container-padding: var(--cp-content-inline-padding);
    --c-field-indicator-inset: var(--cp-content-inline-padding);
  }

  .cp-content__details {
    grid-area: details;
    z-index: var(--c-layer-sticky);
    border-inline-start: 1px solid var(--c-color-border-quiet);
    --cp-details-bg: var(--c-surface-details);
    --_details-inset-shadow: rgb(
      var(--c-shadow-tint) / calc(0.08 * var(--c-shadow-multiplier))
    );
    /* Drawn by the pane inside (see ContentDetailsAside), above the composers
       whose opaque fades would otherwise cover it. */
    --cp-details-edge-shadow: inset 6px 0 6px -6px var(--_details-inset-shadow);
    background-color: var(--cp-details-bg);

    &:dir(rtl) {
      --cp-details-edge-shadow: inset -6px 0 6px -6px
        var(--_details-inset-shadow);
    }
    /* A dragged width outlives the layout it was dragged in, so cap it here. */
    max-inline-size: var(--cp-content-details-max, 90cqi);
    /* Contained in both axes, so the row sets its height rather than the pane:
       the pane is sized from where this ends, and taking its height from the
       pane would let a stale gap hold the page a few pixels too tall. */
    container: content-details / size;
    /* No width of its own while it has a column: stretching to the track is what
       lets the track's range shrink it, and it survives the containment above. */
    justify-self: stretch;
  }

  .cp-content--fixed-details {
    --resize-handle-display: none;
  }

  .cp-content--plain-details > .cp-content__details {
    --cp-details-bg: var(--c-surface-default);
    --cp-details-edge-shadow: none;
    border-inline-start-color: transparent;
  }

  @media (prefers-reduced-motion: no-preference) {
    .cp-content__details--entering {
      animation: cp-details-slide-in 200ms ease-out;
    }

    .cp-content__details--entering:dir(rtl) {
      animation-name: cp-details-slide-in-rtl;
    }
  }

  @keyframes cp-details-slide-in {
    from {
      translate: 100% 0;
    }
  }

  @keyframes cp-details-slide-in-rtl {
    from {
      translate: -100% 0;
    }
  }

  .cp-content__footer {
    display: grid;
    align-content: center;
    border-block-start: 1px solid var(--c-color-border-quiet);
    padding-block: var(--c-spacing-sm);
    padding-inline: var(--cp-container-padding);
    min-height: calc(var(--cp-footer-height) + 1px);
  }

  @media (width < var(--breakpoint-sm)) {
    .cp-body {
      --cp-body-inset: 0px;
    }

    .cp-body__panel {
      border-radius: 0;
    }

    .cp-body--details .cp-body__panel {
      border-start-end-radius: var(--c-radius-xl);
    }
  }

  /**
Folds
 */
  /*
 * Below the sum of the content's floor (600px, `--cp-content-main-min`) and the
 * panel's (280px) one of them would be squeezed past it, so the panel folds to
 * its rail and opens over the content instead. The panel can't query its own
 * width, so these query the shell: the sum plus the 50px details rail and the
 * panel's two border pixels. A query condition can't read a custom property,
 * so the sum is written out; keep it in step with the floors and with the
 * wider fold below.
 */
  @container cp-shell (width < 932px) {
    /* Published with or without a column, so a panel opened on a narrow page
       starts out overlaying rather than being folded as the column appears. */
    .cp-content {
      --cp-details-overlay: 1;
    }

    .cp-content--details {
      --cp-details-overlay: 1;
      /* Nothing else shares the row, so the content keeps no floor of its own. */
      --cp-content-main-min: 0px;
      /* No column is reserved, so the panel opens over the content. */
      --cp-content-details-track: 0px !important;
      /* Past the sidebar variant's tighter cap, which is for sharing the row. */
      --cp-content-details-max: 80cqi !important;
    }

    /* No track to stretch to, so the panel names its own width and hangs off
       the trailing edge. */
    .cp-content--details > .cp-content__details {
      inline-size: var(--cp-content-details-width);
      justify-self: end;
      --cp-details-edge-shadow: none;
      box-shadow: var(--c-shadow-md);
    }
  }

  @media (width >= var(--breakpoint-lg)) {
    /* The same fold 250px sooner, for the one case where a third column shares
       the row: a secondary nav beside the content, counted from its minimum. */
    @container cp-shell (width < 1182px) {
      .cp-content--sidebar {
        --cp-details-overlay: 1;
      }

      .cp-content--sidebar.cp-content--details {
        --cp-details-overlay: 1;
        --cp-content-main-min: 0px;
        --cp-content-details-track: 0px !important;
        --cp-content-details-max: 80cqi !important;
      }

      .cp-content--sidebar.cp-content--details > .cp-content__details {
        inline-size: var(--cp-content-details-width);
        justify-self: end;
        --cp-details-edge-shadow: none;
        box-shadow: var(--c-shadow-md);
      }
    }
  }

  /* Nothing to drag a column against while the panel overlays the content, so
     the handle goes and opening takes most of the width. The collapsed rule is
     more specific, so the rail still wins until something opens it. */
  @container cp-shell (width < 820px) {
    .cp-content--details {
      --resize-handle-display: none;
      --cp-content-details-max: 90cqi !important;
      --cp-content-details-width: 90cqi !important;
    }
  }

  /**
Content view
 */
  .cp-content-view {
    /* Lets what's inside (e.g. the element index toolbar) respond to the room
       the content actually has, rather than the viewport. */
    container: cp-content-view / inline-size;
    padding-block-end: var(--cp-content-block-start);
  }

  /* Without a toolbar to put it below, the top space goes above the content. */
  .cp-content-view--no-toolbar {
    padding-block-start: var(--cp-content-block-start);
  }

  .cp-content-view--constrained {
    /* The default lives in `cp.css`; a page passing a length overrides it
       inline through `contentMaxWidth`. */
    max-width: var(--cp-content-max-width);
    margin-block: 0;
    margin-inline: auto;
  }
</style>
