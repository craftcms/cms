import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, nextTick, reactive, ref, type App} from 'vue';

const state = vi.hoisted(() => ({
  page: null as any,
}));

const isLarge = ref(true);

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => state.page,
}));

vi.mock('@/common/composables/useCpBreakpoints', () => ({
  cpBreakpoints: {greaterOrEqual: () => isLarge},
}));

vi.mock('@/common/composables/useGlobalSidebar', () => ({
  useGlobalSidebar: () => ({
    toggle: vi.fn(),
    toggleButton: ref<HTMLElement | null>(null),
    collapsed: ref(false),
    width: ref('240px'),
  }),
}));

let app: App | null = null;
const extraElements: HTMLElement[] = [];

afterEach(() => {
  app?.unmount();
  app = null;
  extraElements.splice(0).forEach((el) => el.remove());
});

function appendElement<T extends HTMLElement>(el: T): T {
  document.body.append(el);
  extraElements.push(el);
  return el;
}

async function mountTopBar(
  large: boolean,
  {aiAssistant = false, devMode = false, maintenanceMode = false} = {}
) {
  isLarge.value = large;
  state.page = reactive({
    url: '/admin',
    props: {
      craft: {
        csrfTokenValue: 'token',
        csrfTokenName: 'CRAFT_CSRF_TOKEN',
        system: {name: 'Craft CMS', icon: null, logo: null},
        app: {
          version: '6.0.0',
          edition: {name: 'Pro', handle: 'pro', value: 2},
        },
        site: null,
        readOnly: false,
        maintenanceMode,
        devMode,
        allowAdminChanges: true,
        currentUser: {
          username: 'admin',
          email: 'admin@example.com',
          id: 1,
          thumbHtml: null,
          avatar: {
            name: 'Admin',
            src: null,
            srcset: null,
            animated: false,
            photoColors: ['red', 'blue'],
          },
          customThumb: false,
          name: 'Admin',
          aiAssistant,
        },
        general: {
          cpTrigger: 'admin',
          actionTrigger: 'actions',
          csrfTokenName: 'CRAFT_CSRF_TOKEN',
          useEmailAsUsername: false,
          rememberedUserSessionDuration: 0,
          defaultCpLocale: 'en-US',
          notifications: [],
        },
        nav: [],
        navBadges: {},
        orientation: 'ltr',
        actionUrl: 'https://example.test/actions',
        cpUrl: 'https://example.test/admin',
        baseApiUrl: 'https://example.test/api',
      },
    },
  });

  const {default: CpTopBar} = await import('./CpHeaderBar.vue');
  const container = appendElement(document.createElement('div'));
  app = createApp(CpTopBar);

  app.mount(container);
  await nextTick();

  return container;
}

function sectionClasses(container: HTMLElement) {
  return [...container.querySelectorAll('.cp-header-bar > *')].map(
    (el) => el.className
  );
}

it('orders sections to match the desktop visual layout (breadcrumbs first)', async () => {
  const container = await mountTopBar(true);

  expect(sectionClasses(container)).toEqual([
    'cp-header-bar__breadcrumbs',
    'cp-header-bar__end',
  ]);
});

it('orders sections to match the mobile visual layout (breadcrumbs last)', async () => {
  const container = await mountTopBar(false);

  expect(sectionClasses(container)).toEqual([
    'cp-header-bar__start',
    'cp-header-bar__end',
    'cp-header-bar__breadcrumbs',
  ]);
});

// From `lg` up, Ask AI is in the global footer instead.
it.each([
  {aiAssistant: true, large: false, shown: true},
  {aiAssistant: true, large: true, shown: false},
  {aiAssistant: false, large: false, shown: false},
])(
  'offers Ask AI in the header only below lg, when it’s available (%o)',
  async ({aiAssistant, large, shown}) => {
    const container = await mountTopBar(large, {aiAssistant});

    expect(container.querySelector('#cp-assistant-toggle') !== null).toBe(
      shown
    );
  }
);

// From `lg` up, the global footer has them instead.
it.each([
  {large: false, shown: true},
  {large: true, shown: false},
])(
  'shows About Craft CMS and the system’s modes in the header only below lg (%o)',
  async ({large, shown}) => {
    const container = await mountTopBar(large, {
      devMode: true,
      maintenanceMode: true,
    });

    expect(container.querySelector('#about-craft-trigger') !== null).toBe(
      shown
    );
    expect(container.querySelectorAll('.cp-header-bar__mode')).toHaveLength(
      shown ? 2 : 0
    );
  }
);
