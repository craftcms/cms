import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, nextTick, reactive} from 'vue';

const state = vi.hoisted(() => ({
  page: null as any,
}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => state.page,
}));

let container: HTMLElement;
let app: ReturnType<typeof createApp> | null = null;

afterEach(() => {
  app?.unmount();
  app = null;
  container?.remove();
});

/** The nav as the server now sends it: no selection, no badge counts. */
const nav = () => [
  {
    label: 'Entries',
    href: '/admin/content/entries',
    id: 'nav-admin-content-entries',
    icon: null,
    selected: false,
    badgeCount: 0,
    external: false,
    group: false,
    subnav: false,
  },
  {
    label: 'Utilities',
    href: '/admin/utilities',
    id: 'nav-admin-utilities',
    icon: null,
    selected: false,
    badgeCount: 0,
    external: false,
    group: false,
    subnav: false,
  },
];

async function mount(
  url: string,
  navBadges: Record<string, number> = {},
  {
    tree = nav(),
    iconOnly = false,
    queue = {},
  }: {tree?: Array<any>; iconOnly?: boolean; queue?: Record<string, any>} = {}
) {
  const {default: MainNav} = await import('./MainNav.vue');

  state.page = reactive({
    url,
    props: {
      craft: {nav: tree, navBadges},
      queue: {
        displayedJob: null,
        hasReservedJobs: false,
        hasWaitingJobs: false,
        ...queue,
      },
    },
  });

  container = document.createElement('div');
  document.body.append(container);
  app = createApp(MainNav, {iconOnly});
  app.mount(container);
  await nextTick();

  return Array.from(container.querySelectorAll('craft-nav-item'));
}

const byLabel = (items: Array<Element>, label: string) =>
  items.find((item) => item.textContent?.includes(label)) as any;

it('follows the url when the page changes, not a server-set flag', async () => {
  // The tree is a once-prop now: it's sent on the first response and held, so
  // it carries no selection and the same objects are still here on the next
  // page. Only the url tells the sidebar where it is.
  const items = await mount('/admin/content/entries');

  expect(byLabel(items, 'Entries').active).toBe(true);
  expect(byLabel(items, 'Utilities').active).toBe(false);

  state.page.url = '/admin/utilities/system-report';
  await nextTick();

  expect(byLabel(items, 'Entries').active).toBe(false);
  expect(byLabel(items, 'Utilities').active).toBe(true);
});

it('selects the page a visit is on its way to until the visit fails', async () => {
  const items = await mount('/admin/content/entries');
  const visit = {
    url: new URL('/admin/utilities', window.location.origin),
    method: 'get',
    prefetch: false,
    async: false,
    only: [],
    except: [],
    completed: false,
  };

  document.dispatchEvent(
    new CustomEvent('inertia:before', {detail: {visit}, cancelable: true})
  );
  await Promise.resolve();
  await nextTick();

  expect(byLabel(items, 'Entries').active).toBe(false);
  expect(byLabel(items, 'Utilities').active).toBe(true);

  document.dispatchEvent(new CustomEvent('inertia:finish', {detail: {visit}}));
  await nextTick();

  expect(byLabel(items, 'Entries').active).toBe(true);
  expect(byLabel(items, 'Utilities').active).toBe(false);
});

it('still re-reads the nav when the page prop is replaced', async () => {
  // Inertia hands over a whole new props object on each visit, and MainNav
  // lives in the sidebar and never remounts — so that object has to be the
  // computed's dependency or the sidebar keeps whichever nav it first drew.
  await mount('/admin/content/entries');

  state.page.props = {
    ...state.page.props,
    craft: {
      nav: [{...nav()[0], label: 'Renamed'}],
      navBadges: {},
    },
  };
  await nextTick();

  const items = Array.from(container.querySelectorAll('craft-nav-item'));

  expect(items.map((item) => item.textContent?.trim())).toEqual(['Renamed']);
});

it('applies badge counts that arrive alongside the tree', async () => {
  // Counts change without the tree changing, so they ride separately.
  const items = await mount('/admin/content/entries', {
    'nav-admin-utilities': 3,
  });
  const badge = byLabel(items, 'Utilities').querySelector(
    'craft-badge-indicator[slot="actions"]'
  );

  expect(Number(badge?.badgeCount ?? badge?.getAttribute('badge-count'))).toBe(
    3
  );
  expect(byLabel(items, 'Utilities').indicator).toBe(false);
  expect(
    byLabel(items, 'Entries').querySelector('craft-badge-indicator')
  ).toBeNull();
});

it('marks a count with a dot on an item with children', async () => {
  const tree = [
    {
      ...nav()[1],
      subnav: [
        {
          ...nav()[1],
          label: 'Updates',
          href: '/admin/utilities/updates',
          id: 'nav-admin-utilities-updates',
        },
      ],
    },
  ];
  const items = await mount(
    '/admin/content/entries',
    {'nav-admin-utilities': 3},
    {tree}
  );
  const utilities = items[0] as any;

  expect(utilities.indicator).toBe(true);
  expect(
    utilities.querySelector(':scope > craft-badge-indicator[slot="actions"]')
  ).toBeNull();
});

it('leaves the dot off an item without children in the icon-only rail', async () => {
  const items = await mount(
    '/admin/content/entries',
    {'nav-admin-utilities': 3},
    {iconOnly: true}
  );

  expect(byLabel(items, 'Utilities').hasAttribute('icon-only')).toBe(true);
  expect(byLabel(items, 'Utilities').indicator).toBe(false);
});

it('links each item where it says it does', async () => {
  // Without this, a rename that missed the template left every item pointing
  // at the current page: clicking one reloaded rather than navigating, and
  // nothing failed. Property when the element has upgraded, attribute when
  // it hasn't.
  const items = await mount('/admin/content/entries');

  expect(
    items.map((item) => (item as any).href ?? item.getAttribute('href'))
  ).toEqual(['/admin/content/entries', '/admin/utilities']);
});

it('drops top-level group headings from the collapsed rail', async () => {
  const [entries, utilities] = nav();
  const tree = [
    {...entries, group: false},
    {
      ...utilities,
      label: 'Administration',
      href: null,
      id: 'nav-admin',
      group: true,
      subnav: [utilities],
    },
  ];
  const label = (item: Element) => item.textContent?.trim();

  const expanded = await mount('/admin/content/entries', {}, {tree});
  expect(expanded.filter((item) => item.hasAttribute('group'))).toHaveLength(1);

  app?.unmount();
  container.remove();

  const collapsed = await mount(
    '/admin/content/entries',
    {},
    {tree, iconOnly: true}
  );
  expect(collapsed.some((item) => item.hasAttribute('group'))).toBe(false);
  expect(collapsed.map(label)).toEqual(['Entries', 'Utilities']);
});

it('counts a source once its deferred badge counts arrive, and keeps them across visits', async () => {
  const tree = [
    {
      ...nav()[0],
      subnav: [
        {
          ...nav()[0],
          label: 'Blog',
          href: '/admin/content/entries/blog',
          id: 'nav-content-entries-source-sectionabc',
        },
      ],
    },
  ];
  await mount('/admin/content/entries/blog', {}, {tree});

  const badge = () =>
    container.querySelector('craft-badge-indicator[slot="actions"]') as any;
  const count = () =>
    badge()
      ? Number(badge().badgeCount ?? badge().getAttribute('badge-count'))
      : null;

  expect(count()).toBeNull();

  state.page.props = {
    ...state.page.props,
    navSourceBadges: {'nav-content-entries-source-sectionabc': 7},
  };
  await nextTick();

  expect(count()).toBe(7);
  expect(badge().altText ?? badge().getAttribute('alt-text')).toBe('7 items');

  state.page.deferredProps = {default: ['navSourceBadges']};
  state.page.props = {...state.page.props, navSourceBadges: undefined};
  await nextTick();

  expect(count()).toBe(7);

  state.page.deferredProps = {};
  state.page.props = {...state.page.props};
  await nextTick();

  expect(count()).toBeNull();
});

it('keeps a section with a subnav on the trail, not current, for a page beneath it that none of its children claim', async () => {
  const users = {
    ...nav()[1],
    label: 'Users',
    href: '/admin/users',
    id: 'nav-admin-users',
    subnav: [
      {...nav()[1], label: 'All users', href: '/admin/users?source=*'},
      {...nav()[1], label: 'Admins', href: '/admin/users?source=admins'},
    ],
  };
  const tree = [users, nav()[1]];

  for (const url of ['/admin/myaccount', '/admin/users/5/permissions']) {
    const items = await mount(url, {}, {tree});
    const item = byLabel(items, 'Users');

    expect([url, item.active, item.current]).toEqual([url, true, false]);
    app?.unmount();
    app = null;
    container.remove();
  }

  // With no subnav to fall short of, a page beneath an item is still its own.
  const items = await mount('/admin/utilities/system-report', {}, {tree});

  expect(byLabel(items, 'Utilities').current).toBe(true);
});

it('runs the queue when the page says jobs are waiting', async () => {
  await import('@/modules/navigation/components/cp-queue-indicator');
  const {QueueService} = await import('@/modules/queue/queue');
  const runQueue = vi
    .spyOn(QueueService.getInstance(), 'runQueue')
    .mockResolvedValue();

  try {
    await mount('/admin/dashboard', {}, {queue: {hasWaitingJobs: true}});
    const indicator = container.querySelector('cp-queue-indicator') as any;
    await indicator.updateComplete;

    expect(indicator.hasWaitingJobs).toBe(true);
    expect(runQueue).toHaveBeenCalledOnce();
  } finally {
    runQueue.mockRestore();
  }
});
