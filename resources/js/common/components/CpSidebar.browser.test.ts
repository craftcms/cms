import '../../../css/cp.css';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {computed, createApp, nextTick, reactive, ref, type App} from 'vue';
import '@/modules/navigation/components/cp-queue-indicator';

const state = vi.hoisted(() => ({
  page: null as any,
  sidebar: null as unknown as {
    mode: 'docked' | 'floating';
    visibility: 'visible' | 'hidden';
  },
}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => state.page,
}));

vi.mock('@/common/composables/useGlobalSidebar', () => ({
  useGlobalSidebar: () => ({
    sidebar: state.sidebar,
    collapsed: computed(
      () =>
        state.sidebar.mode === 'docked' && state.sidebar.visibility === 'hidden'
    ),
    toggle: () => {},
    close: () => {},
    toggleButton: ref(null),
    icon: computed(() => 'arrow-left-to-line'),
  }),
}));

vi.mock('@/common/composables/useCpBreakpoints', () => ({
  cpBreakpoints: {greaterOrEqual: () => ref(false)},
}));

let app: App | null = null;

afterEach(() => {
  app?.unmount();
  app = null;
  document.body.innerHTML = '';
  document.documentElement.removeAttribute('dir');
});

async function mountSidebar(
  mode: 'docked' | 'floating',
  visibility: 'visible' | 'hidden',
  dir: 'ltr' | 'rtl',
  {nav = [], displayedJob = null}: {nav?: Array<any>; displayedJob?: any} = {}
): Promise<HTMLElement> {
  document.documentElement.dir = dir;
  state.sidebar = reactive({mode, visibility});
  state.page = reactive({
    url: '/admin',
    props: {
      craft: {
        maintenanceMode: false,
        system: {name: 'Craft CMS', icon: null, logo: null},
        site: null,
        app: {version: '6.0.0', edition: {name: 'Pro'}},
        general: {cpTrigger: 'admin'},
        nav,
        navBadges: {},
      },
      queue: {
        displayedJob,
        hasReservedJobs: false,
        hasWaitingJobs: false,
      },
    },
  });

  const {default: CpSidebar} = await import('./CpSidebar.vue');
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp(CpSidebar);
  app.mount(container);
  await nextTick();

  const sidebar = document.querySelector<HTMLElement>('.cp-sidebar')!;
  await Promise.all(
    sidebar.getAnimations().map((animation) => animation.finished)
  );

  return sidebar;
}

describe.each(['ltr', 'rtl'] as const)('floating, in %s', (dir) => {
  it('sits off the page, hidden, while it’s closed', async () => {
    const sidebar = await mountSidebar('floating', 'hidden', dir);
    const rect = sidebar.getBoundingClientRect();

    expect(getComputedStyle(sidebar).visibility).toBe('hidden');
    expect(rect.right <= 0 || rect.left >= innerWidth).toBe(true);
  });

  it('sits on the page, visible, while it’s open', async () => {
    const sidebar = await mountSidebar('floating', 'visible', dir);
    const rect = sidebar.getBoundingClientRect();

    expect(getComputedStyle(sidebar).visibility).toBe('visible');
    expect(rect.left >= 0 && rect.right <= innerWidth).toBe(true);
  });
});

it('shows only a queue job’s progress ring when docked and collapsed', async () => {
  const sidebar = await mountSidebar('docked', 'hidden', 'ltr', {
    nav: [
      {
        label: 'Entries',
        href: '/admin/content/entries',
        id: 'nav-admin-content-entries',
        icon: 'newspaper',
        selected: false,
        badgeCount: 0,
        external: false,
        group: false,
        subnav: false,
      },
    ],
    displayedJob: {
      uid: 'job',
      description: 'Updating search indexes',
      dateCreated: '',
      progress: 40,
      progressLabel: '1 of 3',
      status: {label: 'Reserved', value: 2},
      delay: 0,
      label: '',
    },
  });
  const indicator = sidebar.querySelector('cp-queue-indicator') as any;
  await indicator.updateComplete;
  const jobItem = indicator.shadowRoot.querySelector('craft-nav-item');
  await jobItem.updateComplete;
  const entriesItem = sidebar.querySelector('craft-nav-item') as any;
  await entriesItem.updateComplete;

  const row = (item: Element) =>
    item.shadowRoot!.querySelector('.nav-item')!.getBoundingClientRect();
  // The same square as the other items' icons.
  expect(row(jobItem).width).toBeGreaterThan(0);
  expect(row(jobItem).width).toBe(row(entriesItem).width);
  expect(row(jobItem).height).toBe(row(entriesItem).height);

  // Nothing spills past the rail for the nav to scroll to.
  const body = sidebar.querySelector<HTMLElement>('.cp-sidebar__body')!;
  body.scrollLeft = 100;
  expect(body.scrollLeft).toBe(0);
});
