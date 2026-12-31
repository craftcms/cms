import {
  createInertiaApp,
  http as inertiaHttp,
  router,
  usePage,
} from '@inertiajs/vue3';
import type {Page} from '@inertiajs/core';
import {handleControlPanelLinks} from '@/common/inertia-links';
import {observeExternalLinks} from '@craftcms/ui/utilities/external-links';
import type {DefineComponent} from 'vue';
import {setTranslations, t} from '@craftcms/ui/utilities/translate';
import {http} from '@craftcms/ui/utilities/api/http';
import {setUrlDefaults} from '@/wayfinder';
import {
  inertiaPageRegistry,
  preloadInertiaPage,
  resolveInertiaPage,
} from './inertia-pages.js';
import AppLayout from '@/common/layouts/AppLayout.vue';
import {registerSlideoutGlobals} from '@/common/slideouts';
import {useAnnouncer} from '@/common/composables/useAnnouncer';
import {configureIcons} from './icons.js';
import {installSessionTimeout} from '@/modules/auth/session-timeout';
import {installClipboard} from '@/modules/elements/clipboard';
import {installElementIndexViewStateSync} from '@/modules/elements/index/view-state-sync';
import {installElementInstanceRefresh} from '@/modules/elements/element-instances';
import {installFieldValueClipboard} from '@/modules/ui/copiedFieldValue';
import {installAnnouncer} from '@/common/announcer';
import {startCanaryAutoUpdates} from '@/modules/canary/auto-update';
import type {CraftData} from '@/common/composables/useCraftData';
import {installNavigationProgress} from '@/modules/navigation/progress';
import {observeFieldToggles} from '@/modules/field-toggle/observe';
import {answerElevatedSessionRequests} from '@/modules/auth/elevated-session';
import {
  broadcast,
  relayBroadcastEvents,
  type BroadcastMessage,
} from '@/common/craft/broadcast';
import {config, installCpApp, queue} from './cp-app';
import {cpComponentRegistry} from './components.js';
import {assistantApi} from './assistant.js';
import {
  elementDetailsPanelRegistry,
  warnDeprecated,
} from './element-details-panels.js';
import type {ScreenPageProps} from '@/common/composables/screen';
import {setUpInertiaMessages} from '@/modules/messages/inertia';
import {setUpImportRunNotifications} from '@/modules/import/run/run-notifications';
import {installUnsavedChangesHistoryGuard} from '@/common/composables/useUnsavedChangesGuard';
import {trackScrollbarWidth} from '@/common/utils/scrollbarWidth';
import {registerSubmitShortcut} from '@/common/utils/submitShortcut';
import {uiValues} from '@/modules/ui/ui-values';
import {runLifecyclePhase} from './lifecycle';

type TranslationStore = Record<string, Record<string, string>>;

interface CpInitialConfig {
  translations?: TranslationStore;
  [key: string]: ScreenPageProps[string] | TranslationStore;
}

let bootedCallbacks: Array<(instance: typeof window.Cp) => void> = [];
let bootingCallbacks: Array<(instance: typeof window.Cp) => void> = [];

/**
 * Pages under these prefixes render outside the CP shell: auth screens wrap
 * `<AuthBase/>` themselves and the installer is a standalone wizard.
 */
const shellLessPagePrefixes = ['auth/', 'install/'];

/**
 * The default Inertia layout. Pages that render `<AppLayout>` inline (to pass
 * it props or fill its slots) opt out with `defineOptions({layout: []})`.
 */
function defaultPageLayout(name: string) {
  if (shellLessPagePrefixes.some((prefix) => name.startsWith(prefix))) {
    return null;
  }

  return AppLayout;
}

function routeSegment(value: string): string {
  return value.toString().replace(/^\/+|\/+$/g, '');
}

const initialConfig: CpInitialConfig | typeof window.Craft = {};

// Create our object
const Cp = {
  initialConfig,

  get $config() {
    return config;
  },

  get $queue() {
    return queue;
  },

  get $inertia() {
    return inertiaPageRegistry;
  },

  get $components() {
    return cpComponentRegistry;
  },

  get $ui() {
    return uiValues;
  },

  // Plugin bundles must use the mounted app's router, not their own module copy.
  get $router() {
    return router;
  },

  get $elementDetailsPanels() {
    return elementDetailsPanelRegistry;
  },

  get $assistant() {
    return assistantApi;
  },

  /** @deprecated Use `$elementDetailsPanels`. */
  get $elementDetailsTabs() {
    warnDeprecated('Cp.$elementDetailsTabs', 'Cp.$elementDetailsPanels');

    return elementDetailsPanelRegistry;
  },

  /**
   * A callback registered once the app has mounted never runs. `onBooted()`
   * from `@craftcms/cp` runs late callbacks straight away.
   */
  booted(callback: (instance: typeof window.Cp) => void) {
    bootedCallbacks.push(callback);
  },

  /**
   * A callback registered once booting has started never runs. `onBooting()`
   * from `@craftcms/cp` runs late callbacks straight away.
   */
  booting(callback: (instance: typeof window.Cp) => void) {
    bootingCallbacks.push(callback);
  },

  config(config: CpInitialConfig | typeof window.Craft) {
    this.initialConfig = config;
  },

  init() {
    config.initialize(this.initialConfig);
    configureIcons(
      config.get('iconBaseUrl', '/vendor/craft/icons'),
      config.get('earthIcon', 'earth-americas')
    );
    installSessionTimeout();

    setUrlDefaults(() => ({
      cpTrigger: routeSegment(String(config.get('cpTrigger') ?? '')),
      actionTrigger: routeSegment(String(config.get('actionTrigger') ?? '')),
    }));

    queue.initialize({
      runAutomatically: config.get('runQueueAutomatically', true),
      enabled: true,
      appId: config.get('systemUid', ''),
      canAccessQueueManager: config.get('canAccessQueueManager', false),
    });

    installAnnouncer();
    installClipboard();
    installElementIndexViewStateSync();
    installElementInstanceRefresh();
    installFieldValueClipboard();
    observeFieldToggles();
    answerElevatedSessionRequests();
    relayBroadcastEvents();

    // The command palette's “Run pending queue jobs”.
    window.addEventListener('craft:run-queue', () => {
      void queue.runQueue({force: true});
    });

    setTranslations(this.initialConfig.translations ?? {});
  },

  /**
   * @param page The initial page, when the root view has already parsed it. Inertia reads it from the DOM otherwise.
   */
  async start(page?: Page) {
    this.init();

    http.defaults.headers['X-Requested-With'] = 'XMLHttpRequest';
    http.defaults.headers['X-CSRF-TOKEN'] = this.$config.get('csrfTokenValue');

    bootingCallbacks.forEach((callback) => callback(this));
    bootingCallbacks = [];
    runLifecyclePhase('booting');

    // Before the app mounts, so the shell keeps clear of the page scrollbar from the first paint.
    trackScrollbarWidth();

    // Before the app mounts, so the first page's messages have somewhere to go.
    setUpInertiaMessages();
    setUpImportRunNotifications();
    relayPageBroadcasts();

    // Before Inertia starts, so its history listener runs after this one's.
    installUnsavedChangesHistoryGuard();

    // A prefetched page's component loads with its response, rather than once
    // its link is clicked.
    inertiaHttp.onResponse((response) => {
      preloadInertiaPage(response);

      return response;
    });

    await createInertiaApp({
      page,
      resolve: async (name) => {
        const page = await resolveInertiaPage(name);

        // SAFETY: the registry only accepts Vue defineComponent/SFC pages.
        return page as DefineComponent;
      },
      layout: defaultPageLayout,
      // Replaced by installNavigationProgress(), installed below.
      progress: false,
      title: (title) => `${title} - ${this.$config.get('systemName')}`,
      withApp(app) {
        installCpApp(app);
      },
    });

    handleNonInertiaRequests();
    handleControlPanelLinks();
    observeExternalLinks();
    handleAccessibleRouting();
    installNavigationProgress();
    registerSlideoutGlobals();
    registerSubmitShortcut();

    // Craft CMS Canary shows admins its updates, and checks for them if the scheduler isn't
    const craftApp = (usePage()?.props?.craft as CraftData | undefined)?.app;
    if (craftApp?.canaryUpdate) {
      startCanaryAutoUpdates(craftApp.canaryUpdate, craftApp.canaryVersion);
    }

    bootedCallbacks.forEach((callback) => callback(this));
    bootedCallbacks = [];
    runLifecyclePhase('booted');
  },
};

/**
 * When navigating to a new page, set keyboard focus on the route focus anchor and
 * announce route change.
 */
/**
 * Broadcasts the messages the server queued for the page with
 * `session()->broadcastToJs()`, such as a full-page element save, so other
 * tabs and this one hear about them. `success` and `error` cover visits, and the first
 * `navigate` the page the CP loaded on; later `navigate`s restore history,
 * whose messages have already gone out.
 */
function relayPageBroadcasts() {
  const relay = (page: {props: Record<string, unknown>}) => {
    const messages = page.props.broadcasts as BroadcastMessage[] | undefined;
    messages?.forEach(broadcast);
  };

  const stopInitial = router.on('navigate', (event) => {
    stopInitial();
    relay(event.detail.page);
  });
  router.on('success', (event) => relay(event.detail.page));
  // A visit that comes back with validation errors fires this instead, after
  // its page is in place.
  router.on('error', () => relay(usePage()));
}

function handleAccessibleRouting() {
  const {announce} = useAnnouncer();
  let previousPathname = window.location.pathname;
  router.on('navigate', (event) => {
    const {props, url} = event.detail.page;
    const pathname = new URL(url, window.location.origin).pathname;
    if (pathname === previousPathname) return;
    previousPathname = pathname;

    // A frame later, once the new page has finished rendering: focusing makes
    // the browser lay the page out, and a layout taken while the page is
    // still being built is thrown away and done again.
    requestAnimationFrame(() =>
      document.getElementById('route-focus-anchor')?.focus()
    );

    if (!props.title) return;

    announce(t('Navigated to {title} page', {title: props.title}));
  });
}

function handleNonInertiaRequests() {
  let fallbackUrl = '';

  // `before` rather than `start`: a visit that reuses a prefetched response
  // never fires `start`.
  router.on('before', (event) => {
    const visit = event.detail.visit;

    if (visit.prefetch) {
      return;
    }

    fallbackUrl = visit.method === 'get' && !visit.async ? visit.url.href : '';
  });

  // Show non-Inertia HTML responses, including error pages, as full pages
  // instead of Inertia's modal.
  router.on('httpException', (event) => {
    const response = event.detail.response;

    if (!response.headers['content-type']?.includes('text/html')) {
      return;
    }

    if (response.headers['x-redirect']) {
      fallbackUrl = response.headers['x-redirect'];
    }

    event.preventDefault();

    if (fallbackUrl) {
      window.location.assign(fallbackUrl);
      return;
    }

    // There's no URL to reload (e.g. a failed POST), so render the response
    // in place of the current document.
    document.open();
    document.write(String(response.data));
    document.close();
  });
}

export default Cp;
