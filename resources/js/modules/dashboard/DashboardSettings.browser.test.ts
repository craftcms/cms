import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/reorder-button/reorder-button';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/select-color/select-color';
import '@craftcms/ui/components/slide-picker-button/slide-picker-button';
import '@craftcms/ui/components/dialog/dialog';
import {createApp, h, nextTick, ref} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {cdp} from 'vite-plus/test/browser';
import {contrast} from '../../../../packages/craftcms-ui/test/contrast';
import {pixels} from '../../../../packages/craftcms-ui/test/pixels';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {composedContains} from '@craftcms/ui/utilities/focus-out';
import {expectOwnTarget} from '@/test/expect-own-target';
import DashboardSettings from './DashboardSettings.vue';
import {confirmTabRemoval} from './tabDialogs';
import DetailsPanelContent from '@/common/components/DetailsPanelContent.vue';
import type {DetailsPanel} from '@/common/components/detailsPanels';
import type {DashboardSettingsTab, DashboardWidget} from './types';

const state = vi.hoisted(() => ({loadSettingsUi: vi.fn()}));
vi.mock('./settingsUi', () => ({loadSettingsUi: state.loadSettingsUi}));

let app: ReturnType<typeof createApp> | undefined;

beforeEach(() => {
  state.loadSettingsUi.mockResolvedValue({
    scope: ['widget2-settings'],
    nodes: [],
    values: {},
    errors: [],
    globalErrors: [],
    refreshable: false,
  });
});

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = '';
});

const browser = vi.hoisted(() => ({mobile: false}));
vi.mock('@craftcms/garnish', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/garnish')>()),
  isMobileBrowser: () => browser.mobile,
}));

function widget(id: number, title: string): DashboardWidget {
  return {id, title, name: title, colspan: 1, maxColspan: 2} as DashboardWidget;
}

it('opens with only the tab being shown expanded', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
          {key: 't-news', name: 'News', widgets: [widget(2, 'Updates')]},
          {key: 'u-mine', name: 'Mine', widgets: []},
        ],
        selectedTab: 't-news',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  for (const [name, expanded] of [
    ['General', 'false'],
    ['News', 'true'],
    ['Mine', 'false'],
  ]) {
    await expect
      .element(page.getByRole('button', {name, exact: true}))
      .toHaveAttribute('aria-expanded', expanded);
  }
  await expect
    .element(page.elementLocator(document.getElementById('widget-label-2')!))
    .toBeVisible();
  await expect
    .element(page.elementLocator(document.getElementById('widget-label-1')!))
    .not.toBeVisible();
});

describe('heading levels', () => {
  const tabs = [{key: 'main', name: 'General', widgets: [widget(1, 'Feed')]}];
  const props = {
    tabs,
    selectedTab: 'main',
    columns: 2,
    busy: false,
    colors: ['red'] as CraftCms.Cms.Shared.Enums.Color[],
  };

  function mount(render: () => ReturnType<typeof h>): void {
    const container = document.createElement('div');
    document.body.append(container);
    app = createApp({setup: () => render});
    app.mount(container);
  }

  it('nest under the page’s heading on their own', async () => {
    mount(() => h(DashboardSettings, props));
    await nextTick();

    await expect
      .element(page.getByRole('heading', {name: 'Dashboard Layout', level: 2}))
      .toBeInTheDocument();
    await expect
      .element(page.getByRole('heading', {name: 'General', level: 3}))
      .toBeInTheDocument();
    await expect
      .element(page.getByRole('heading', {name: 'Feed', level: 4}))
      .toBeInTheDocument();
  });

  it('nest under the details panel’s heading inside one', async () => {
    const panel = {
      id: 'dashboard-settings',
      label: 'Dashboard Settings',
      headingId: 'panel-heading',
    } as DetailsPanel;
    mount(() =>
      h(DetailsPanelContent, {panel}, () =>
        h(DashboardSettings, {...props, inPanel: true})
      )
    );
    await nextTick();

    await expect
      .element(
        page.getByRole('heading', {name: 'Dashboard Settings', level: 3})
      )
      .toBeInTheDocument();
    await expect
      .element(page.getByRole('heading', {name: 'General', level: 4}))
      .toBeInTheDocument();
    await expect
      .element(page.getByRole('heading', {name: 'Feed', level: 5}))
      .toBeInTheDocument();
  });
});

it('puts each name before its handle, which is still drawn first', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        // A lone tab or widget has nowhere to move, so its handle is left out.
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [widget(1, 'Feed'), widget(2, 'Updates')],
          },
          {key: 'news', name: 'News', widgets: []},
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  for (const [name, handleName] of [
    ['General', 'Reorder General'],
    ['Feed', 'Reorder Feed'],
  ]) {
    const heading = page.getByRole('heading', {name, exact: true}).element();
    // Vue sets the handle's label as a property, not an attribute.
    const handle = [
      ...document.querySelectorAll<CraftReorderButton>('craft-reorder-button'),
    ].find((button) => button.label === handleName);
    if (!handle) {
      throw new Error(`No handle labeled “${handleName}”`);
    }

    expect(
      heading.compareDocumentPosition(handle) &
        Node.DOCUMENT_POSITION_FOLLOWING,
      `${handleName} follows its heading`
    ).toBeTruthy();
    expect(
      handle.getBoundingClientRect().right,
      `${handleName} is drawn first`
    ).toBeLessThanOrEqual(heading.getBoundingClientRect().left);
  }
});

describe('in forced colors', () => {
  afterEach(async () => {
    await cdp().send('Emulation.setEmulatedMedia', {features: []});
  });

  /**
   * How well the outline just outside `box`'s start edge stands out from
   * the inside of the box, halfway down it.
   */
  async function startEdgeContrast(root: Element, box: Element) {
    const rect = box.getBoundingClientRect();
    const middle = rect.top + rect.height / 2;
    const shot = await pixels(root);

    return {
      edge: shot.atPoint(rect.left - 0.5, middle),
      contrast: contrast(
        shot.atPoint(rect.left - 0.5, middle),
        shot.atPoint(rect.left + 4, middle)
      ),
    };
  }

  it('outline each tab and its widgets, and mark a tab a widget would move onto', async () => {
    // Small enough that the test frame isn't scaled to fit, which pixels() needs.
    await page.viewport(414, 720);
    await cdp().send('Emulation.setEmulatedMedia', {
      features: [{name: 'forced-colors', value: 'active'}],
    });
    const container = document.createElement('div');
    container.style.padding = '16px';
    document.body.append(container);
    app = createApp({
      setup: () => () =>
        h(DashboardSettings, {
          tabs: [
            {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
            {key: 'news', name: 'News', widgets: []},
          ],
          selectedTab: 'main',
          columns: 2,
          busy: false,
          colors: ['red'] as CraftCms.Cms.Shared.Enums.Color[],
        }),
    });
    app.mount(container);
    await nextTick();

    const [general, news] = [
      ...container.querySelectorAll<HTMLElement>('[data-tab-key]'),
    ];
    const content = general!.querySelector('.fld-tabcontent')!;
    const collapsed = news!.querySelector('.tab')!;
    for (const box of [content, collapsed]) {
      expect(
        (await startEdgeContrast(container, box)).contrast
      ).toBeGreaterThanOrEqual(3);
    }

    // What a widget dragged over the tab sets (see getDropIntoId()). A real
    // drag can't be held mid-way here.
    const before = (await startEdgeContrast(container, collapsed)).edge;
    news!.classList.add('dashboard-settings__tab--drop-target');
    const marked = await startEdgeContrast(container, collapsed);
    expect(marked.contrast).toBeGreaterThanOrEqual(3);
    expect(marked.edge, 'drawn apart from an unmarked tab').not.toBe(before);
  });
});

it('points out the widget whose row has focus, as it does on hover', async () => {
  const highlights: (number | null)[] = [];
  const outside = document.createElement('button');
  outside.textContent = 'Outside';
  const container = document.createElement('div');
  document.body.append(outside, container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [widget(1, 'Feed'), widget(2, 'Updates')],
          },
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        onHighlight: (highlighted: DashboardWidget | null) =>
          highlights.push(highlighted?.id ?? null),
      }),
  });
  app.mount(container);
  await nextTick();

  await focusButton('Reorder Feed');
  await vi.waitFor(() => expect(highlights.at(-1)).toBe(1));

  const before = highlights.length;
  await userEvent.tab();
  expect(composedContains(rowOf(1), deepActive()!)).toBe(true);
  expect(highlights.slice(before)).not.toContain(null);

  await focusButton('Reorder Updates');
  await vi.waitFor(() => expect(highlights.at(-1)).toBe(2));

  outside.focus();
  await vi.waitFor(() => expect(highlights.at(-1)).toBeNull());
});

async function focusButton(name: string): Promise<void> {
  const button = page.getByRole('button', {name, exact: true});
  await expect.element(button).toBeVisible();
  (button.element() as HTMLElement).focus();
}

function rowOf(id: number): HTMLElement {
  return document.querySelector<HTMLElement>(`[data-widget-id="${id}"]`)!;
}

function deepActive(): Element | null {
  let active = document.activeElement;
  while (active?.shadowRoot?.activeElement) {
    active = active.shadowRoot.activeElement;
  }
  return active;
}

it('moves a widget to another tab from its handle’s menu', async () => {
  const moves: [number, string, string][] = [];
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
          {key: 'u-mine', name: 'Mine', widgets: []},
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        onMove: (moved: DashboardWidget, to: string, from: string) =>
          moves.push([moved.id, to, from]),
      }),
  });
  app.mount(container);
  await nextTick();

  await page.getByRole('button', {name: 'Reorder Feed', exact: true}).click();
  await page.getByRole('button', {name: 'Move to Mine'}).click();

  await vi.waitFor(() => expect(moves).toEqual([[1, 'u-mine', 'main']]));
});

it('moves a tab with the arrow keys from its handle’s Move', async () => {
  const reorders: [number, number][] = [];
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {key: 'main', name: 'General', widgets: []},
          {key: 't-news', name: 'News', widgets: []},
          {key: 'u-mine', name: 'Mine', widgets: []},
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        onReorderTabs: (from: number, to: number) => reorders.push([from, to]),
      }),
  });
  app.mount(container);
  await nextTick();

  await page
    .getByRole('button', {name: 'Reorder General', exact: true})
    .click();
  await page.getByRole('button', {name: 'Move', exact: true}).click();
  await userEvent.keyboard('{ArrowDown}{ArrowDown}{Enter}');

  await vi.waitFor(() => expect(reorders).toEqual([[0, 2]]));
});

it('moves a widget dragged onto another tab there, or into its list beside another widget', async () => {
  const moves: [number, string, string, number | undefined][] = [];
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [widget(1, 'Feed'), widget(3, 'Drafts')],
          },
          {key: 'u-mine', name: 'Mine', widgets: [widget(2, 'Updates')]},
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        onMove: (
          moved: DashboardWidget,
          to: string,
          from: string,
          index?: number
        ) => moves.push([moved.id, to, from, index]),
      }),
  });
  app.mount(container);
  await nextTick();

  const handle = page.getByRole('button', {name: 'Reorder Feed', exact: true});
  const mine = page.getByRole('button', {name: 'Mine', exact: true});

  // Within its own tab, it only reorders.
  await handle.dropTo(page.getByRole('heading', {name: 'Drafts'}));
  expect(moves).toEqual([]);

  await handle.dropTo(mine);

  await vi.waitFor(() =>
    expect(moves).toEqual([[1, 'u-mine', 'main', undefined]])
  );
  await expect.element(mine).toHaveAttribute('aria-expanded', 'true');

  // Into its list, it goes beside the widget it's dropped on.
  const updates = document.getElementById('widget-label-2')!.closest('li')!;
  await page
    .getByRole('button', {name: 'Reorder Drafts', exact: true})
    .dropTo(page.elementLocator(updates), {
      targetPosition: {x: 40, y: updates.getBoundingClientRect().height - 4},
    });

  await vi.waitFor(() => expect(moves[1]).toEqual([3, 'u-mine', 'main', 1]));
});

it('shows a widget’s settings in place of the tabs, and goes back to its tab', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  const settings = ref<{openWidget: (id: number) => Promise<void>}>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
          {
            key: 't-news',
            name: 'News',
            widgets: [{...widget(2, 'Updates'), hasSettings: true}],
          },
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  await settings.value!.openWidget(2);

  await expect
    .element(page.getByRole('heading', {name: 'Updates'}))
    .toBeVisible();
  await expect
    .element(page.getByRole('button', {name: 'Save', exact: true}))
    .toBeVisible();
  await expect
    .element(page.elementLocator(document.getElementById('widget-label-1')!))
    .not.toBeVisible();
  expect(state.loadSettingsUi).toHaveBeenCalledWith(
    {widgetId: 2},
    'widget2-settings'
  );

  await page.getByRole('button', {name: 'Back'}).click();

  await expect
    .element(page.getByRole('button', {name: 'News', exact: true}))
    .toHaveAttribute('aria-expanded', 'true');
  await expect
    .element(
      page.elementLocator(
        document.querySelector('[data-widget-actions="2"] [slot="invoker"]')!
      )
    )
    .toHaveFocus();
});

it('shows a widget’s settings when its row is double-clicked, but not its controls or a widget without settings', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [
              widget(1, 'Feed'),
              {...widget(2, 'Updates'), hasSettings: true},
            ],
          },
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();
  state.loadSettingsUi.mockClear();
  const row = document.getElementById('widget-label-2')!.closest('li')!;

  await userEvent.dblClick(document.getElementById('widget-label-1')!);
  await userEvent.dblClick(
    row.querySelector('[data-widget-actions] [slot="invoker"]')!
  );
  expect(state.loadSettingsUi).not.toHaveBeenCalled();

  await userEvent.keyboard('{Escape}');
  await userEvent.dblClick(document.getElementById('widget-label-2')!);

  await expect
    .element(page.getByRole('button', {name: 'Save', exact: true}))
    .toBeVisible();
  expect(state.loadSettingsUi).toHaveBeenCalledWith(
    {widgetId: 2},
    'widget2-settings'
  );
});

it('shows a widget’s settings read-only, with nothing else to change', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  const settings = ref<{openWidget: (id: number) => Promise<void>}>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [{...widget(2, 'Updates'), hasSettings: true}],
          },
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        readOnly: true,
      }),
  });
  app.mount(container);
  await nextTick();

  await expect
    .element(page.getByRole('button', {name: 'New tab'}))
    .not.toBeInTheDocument();

  await page.getByRole('button', {name: 'Actions Updates'}).click();
  await expect
    .element(page.getByRole('button', {name: 'Remove widget'}))
    .toBeDisabled();
  await page.getByRole('button', {name: 'Edit'}).click();

  await expect
    .element(page.getByRole('heading', {name: 'Updates'}))
    .toBeVisible();
  await expect.element(page.getByRole('button', {name: 'Back'})).toBeVisible();
  await expect
    .element(page.getByRole('button', {name: 'Save', exact: true}))
    .not.toBeInTheDocument();
});

it('stays on a widget’s settings while they save', async () => {
  // The save never finishes.
  vi.spyOn(XMLHttpRequest.prototype, 'send').mockImplementation(() => {});
  const container = document.createElement('div');
  document.body.append(container);
  const settings = ref<{
    openWidget: (id: number) => Promise<void>;
    closeWidget: (id: number) => void;
  }>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [
              {...widget(2, 'Updates'), hasSettings: true},
              {...widget(3, 'Feed'), hasSettings: true},
            ],
          },
        ],
        selectedTab: 'main',
        anchor: document.body,
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  await settings.value!.openWidget(2);
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  await expect.element(page.getByRole('button', {name: 'Back'})).toBeDisabled();

  settings.value!.closeWidget(2);
  await settings.value!.openWidget(3);
  await nextTick();

  await expect
    .element(page.getByRole('heading', {name: 'Updates'}))
    .toBeVisible();
});

it('pads a tab added later out to whole grid cells', async () => {
  const tabs = ref([
    {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
  ]);
  const container = document.createElement('div');
  container.style.inlineSize = '320px';
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: tabs.value,
        selectedTab: 'u-new',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  tabs.value = [
    ...tabs.value,
    {
      key: 'u-new',
      name: 'New',
      widgets: [widget(2, 'Updates'), widget(3, 'Stats')],
    },
  ];
  await expect
    .element(page.getByRole('button', {name: 'New', exact: true}))
    .toHaveAttribute('aria-expanded', 'true');

  const root = container.querySelector<HTMLElement>('.dashboard-settings')!;
  const cell = parseFloat(getComputedStyle(root).paddingInlineStart);
  const content = document.getElementById('dashboard-settings-tab-u-new')!;
  expect(cell).toBeGreaterThan(0);

  // Its outline, a pixel past its bottom edge, lands on a row of dots.
  await expect
    .poll(() => (content.getBoundingClientRect().height + 1) % cell)
    .toBe(0);
});

/**
 * The element that paints a control's box: the `craft-button` around it, found
 * from the control's role and name, or the control itself if it isn't in one.
 */
async function targetOf(role: 'button' | 'combobox', name: string) {
  const control = page.getByRole(role, {name, exact: true});
  await expect.element(control).toBeVisible();

  for (
    let node: Node | null = control.element();
    node;
    node =
      node instanceof ShadowRoot
        ? node.host
        : ((node as Element).assignedSlot ?? node.parentNode)
  ) {
    if (node instanceof Element && node.localName === 'craft-button') {
      return node;
    }
  }

  return control.element();
}

function mountOneTab() {
  const container = document.createElement('div');
  container.style.inlineSize = '400px';
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        tabs: [{key: 'main', name: 'General', widgets: [widget(1, 'Feed')]}],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red', 'gray'],
      }),
  });
  app.mount(container);
}

it('gives each control in a widget’s row its own 24px target', async () => {
  mountOneTab();
  await nextTick();

  for (const [role, name] of [
    ['button', 'Reorder Feed'],
    ['combobox', 'Color Feed'],
    ['button', '1 column'],
    ['button', 'Actions Feed'],
  ] as const) {
    expectOwnTarget(await targetOf(role, name));
  }
});

it('gives each control in a tab’s header its own 24px target', async () => {
  mountOneTab();
  await nextTick();

  for (const name of ['Reorder General', 'General', 'Settings General']) {
    expectOwnTarget(await targetOf('button', name));
  }
});

/** The element with focus, looking inside shadow roots. */
function deepActiveElement(): Element | null {
  let active = document.activeElement;
  while (active?.shadowRoot?.activeElement) {
    active = active.shadowRoot.activeElement;
  }
  return active;
}

/**
 * Waits for focus to be on the control with this role and name, or inside it,
 * and returns the control. Only that way round: focus lost to `<body>` is
 * around every control.
 */
async function expectFocusOn(name: string, role: 'button' = 'button') {
  const control = page.getByRole(role, {name, exact: true});
  await expect.element(control).toBeVisible();
  await expect
    .poll(() => {
      const active = deepActiveElement();
      return !!active && composedContains(control.element(), active);
    })
    .toBe(true);
  return control.element();
}

/**
 * Mounts the settings over tabs that change the way Settings → Dashboard
 * changes them, calling `restoreFocus()` once each change is made, as it does.
 */
function mountBuilder(initial: DashboardSettingsTab[]) {
  const tabs = ref(initial);
  const settings = ref<{restoreFocus?: () => Promise<void>}>();
  const without = (id: number) =>
    tabs.value.map((tab) => ({
      ...tab,
      widgets: tab.widgets.filter((widget) => widget.id !== id),
    }));

  const container = document.createElement('div');
  container.style.inlineSize = '400px';
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: tabs.value,
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
        onMove(moved: DashboardWidget, to: string) {
          tabs.value = without(moved.id).map((tab) =>
            tab.key === to ? {...tab, widgets: [...tab.widgets, moved]} : tab
          );
          void settings.value!.restoreFocus?.();
        },
        onRemove(removed: DashboardWidget) {
          tabs.value = without(removed.id);
          void settings.value!.restoreFocus?.();
        },
        async onRemoveTab(key: string) {
          const tab = tabs.value.find((current) => current.key === key)!;
          if (
            tab.widgets.length &&
            !(await confirmTabRemoval(tab.name, tab.widgets.length))
          ) {
            return;
          }
          tabs.value = tabs.value.filter((current) => current !== tab);
          void settings.value!.restoreFocus?.();
        },
      }),
  });
  app.mount(container);
  return {tabs, settings};
}

async function chooseFromMenu(invoker: string, item: string) {
  await page.getByRole('button', {name: invoker, exact: true}).click();
  await page.getByRole('button', {name: item, exact: true}).click();
}

it('focuses a widget moved to a collapsed tab there, opening the tab', async () => {
  mountBuilder([
    {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
    {key: 'u-mine', name: 'Mine', widgets: [widget(2, 'Updates')]},
  ]);
  await nextTick();
  await expect
    .element(page.getByRole('button', {name: 'Mine', exact: true}))
    .toHaveAttribute('aria-expanded', 'false');

  await page.getByRole('button', {name: 'Reorder Feed', exact: true}).click();
  await page.getByRole('button', {name: 'Move to Mine'}).click();

  const handle = await expectFocusOn('Reorder Feed');
  expect(
    composedContains(document.querySelector('[data-tab-key="u-mine"]')!, handle)
  ).toBe(true);
  await expect
    .element(page.getByRole('button', {name: 'Mine', exact: true}))
    .toHaveAttribute('aria-expanded', 'true');
});

it('focuses the next widget after one is removed, then the previous, then its tab', async () => {
  mountBuilder([
    {
      key: 'main',
      name: 'General',
      widgets: [widget(1, 'Feed'), widget(2, 'Updates'), widget(3, 'Stats')],
    },
  ]);
  await nextTick();

  await chooseFromMenu('Actions Updates', 'Remove widget');
  await expectFocusOn('Reorder Stats');

  await chooseFromMenu('Actions Stats', 'Remove widget');
  await expectFocusOn('Reorder Feed');

  await chooseFromMenu('Actions Feed', 'Remove widget');
  await expectFocusOn('General');
});

it('focuses the tab before a removed tab, and leaves focus on its menu button when removal is canceled', async () => {
  mountBuilder([
    {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
    {key: 't-news', name: 'News', widgets: [widget(2, 'Updates')]},
  ]);
  await nextTick();

  await chooseFromMenu('Settings News', 'Remove');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();
  await expectFocusOn('Settings News');

  await chooseFromMenu('Settings News', 'Remove');
  await page.getByRole('button', {name: 'Remove', exact: true}).click();
  await expectFocusOn('General');
  expect(document.querySelector('[data-tab-key="t-news"]')).toBeNull();
});

it('leaves focus alone on a drop after a removal was canceled', async () => {
  mountBuilder([
    {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
    {key: 't-news', name: 'News', widgets: [widget(2, 'Updates')]},
    {key: 'u-mine', name: 'Mine', widgets: []},
  ]);
  await nextTick();

  // Removing News would focus General, the tab before it.
  await chooseFromMenu('Settings News', 'Remove');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();
  await expectFocusOn('Settings News');

  await page
    .getByRole('button', {name: 'Reorder Feed', exact: true})
    .dropTo(page.getByRole('button', {name: 'Mine', exact: true}));
  await vi.waitFor(() =>
    expect(
      document.querySelector('[data-tab-key="u-mine"] [data-widget-id="1"]')
    ).not.toBeNull()
  );
  await new Promise((resolve) => setTimeout(resolve, 100));

  const general = page
    .getByRole('button', {name: 'General', exact: true})
    .element();
  expect(composedContains(general, deepActive()!)).toBe(false);
});

it('leaves focus alone when nothing was moved or removed', async () => {
  const {settings} = mountBuilder([
    {key: 'main', name: 'General', widgets: [widget(1, 'Feed')]},
  ]);
  await nextTick();
  const actions = page.getByRole('button', {name: 'Actions Feed', exact: true});
  (actions.element() as HTMLElement).focus();

  await settings.value!.restoreFocus!();

  await expectFocusOn('Actions Feed');
});

it('focuses a widget’s settings heading on phones and tablets', async () => {
  browser.mobile = true;
  const container = document.createElement('div');
  document.body.append(container);
  const settings = ref<{openWidget: (id: number) => Promise<void>}>();
  app = createApp({
    setup: () => () =>
      h(DashboardSettings, {
        ref: settings,
        tabs: [
          {
            key: 'main',
            name: 'General',
            widgets: [{...widget(2, 'Updates'), hasSettings: true}],
          },
        ],
        selectedTab: 'main',
        columns: 2,
        busy: false,
        colors: ['red'],
      }),
  });
  app.mount(container);
  await nextTick();

  try {
    await settings.value!.openWidget(2);

    await expect
      .element(page.getByRole('heading', {name: 'Updates'}))
      .toHaveFocus();
  } finally {
    browser.mobile = false;
  }
});
