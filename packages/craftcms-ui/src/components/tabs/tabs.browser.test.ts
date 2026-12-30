import {beforeEach, describe, expect, it} from 'vite-plus/test';
import {contrast} from '../../../test/contrast';
import {expectReadableOnHover} from '../../../test/hover-contrast';
import {sizes} from '@src/constants/size';
import './tabs.js';
import '../tab/tab.js';
import '../icon/icon.js';
import '../../styles/cp.css';

const themes = ['light', 'dark'];

beforeEach(() => {
  document.body.innerHTML = '';
});

async function fixture(hostStyle: string): Promise<HTMLElement> {
  const tabs = document.createElement('craft-tabs');
  tabs.setAttribute('style', hostStyle);
  tabs.setAttribute('label', 'Tabs');

  const tab = document.createElement('craft-tab');
  tab.slot = 'tab';
  tab.textContent = 'One';

  const panel = document.createElement('div');
  panel.slot = 'panel';
  panel.style.blockSize = '900px';

  tabs.append(tab, panel);
  document.body.append(tabs);

  await (tabs as HTMLElement & {updateComplete?: Promise<unknown>})
    .updateComplete;
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));
  return tabs;
}

function panels(tabs: HTMLElement): HTMLElement {
  return tabs.shadowRoot!.querySelector<HTMLElement>('[part="panels"]')!;
}

type Strip = HTMLElement & {
  selectedIndex: number;
  updateComplete: Promise<unknown>;
};

async function strip({
  disabled = [] as number[],
  attrs = {} as Record<string, string>,
  icons = false,
  parent = document.body as HTMLElement,
} = {}): Promise<{
  element: Strip;
  tabs: HTMLElement[];
  slottedPanels: HTMLElement[];
}> {
  const element = document.createElement('craft-tabs') as Strip;
  element.setAttribute('label', 'Tabs');

  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }

  for (let index = 0; index < 3; index++) {
    const tab = document.createElement('craft-tab');
    tab.slot = 'tab';
    tab.toggleAttribute('disabled', disabled.includes(index));

    if (icons) {
      const icon = document.createElement('craft-icon');
      icon.setAttribute('name', 'circle-info');
      icon.setAttribute('label', `Tab ${index}`);
      tab.append(icon);
    } else {
      tab.textContent = `Tab ${index}`;
    }

    const panel = document.createElement('div');
    panel.slot = 'panel';
    panel.textContent = `Panel ${index}`;

    element.append(tab, panel);
  }

  parent.append(element);
  await element.updateComplete;

  const tabs = [...element.querySelectorAll<HTMLElement>('craft-tab')];
  await expect.poll(() => tabs[0]!.getAttribute('role')).toBe('tab');

  return {
    element,
    tabs,
    slottedPanels: [...element.querySelectorAll<HTMLElement>('[slot="panel"]')],
  };
}

it.each<{disabled: number[]; attrs: Record<string, string>; expected: number}>([
  {disabled: [], attrs: {}, expected: 0},
  {disabled: [0], attrs: {}, expected: 1},
  {disabled: [], attrs: {'selected-index': '-1'}, expected: 0},
  {disabled: [0], attrs: {'selected-index': '-1'}, expected: 1},
  {disabled: [], attrs: {'selected-index': '5'}, expected: 0},
  {disabled: [1], attrs: {'selected-index': '1'}, expected: 0},
])(
  'selects the first enabled tab given no valid selected-index (disabled: $disabled, attrs: $attrs)',
  async ({disabled, attrs, expected}) => {
    const {element, tabs, slottedPanels} = await strip({disabled, attrs});

    await expect
      .poll(() => tabs.map((tab) => tab.getAttribute('aria-selected')))
      .toEqual(tabs.map((_, index) => String(index === expected)));
    expect(element.selectedIndex).toBe(expected);
    expect(
      slottedPanels.map((panel) => getComputedStyle(panel).display !== 'none')
    ).toEqual(slottedPanels.map((_, index) => index === expected));
  }
);

it('moves focus with the selection', async () => {
  const {element, tabs} = await strip();
  const {userEvent} = await import('vite-plus/test/browser');

  tabs[0]!.focus();

  for (const [key, expected] of [
    ['{ArrowRight}', 1],
    ['{End}', 2],
    ['{ArrowRight}', 0],
    ['{ArrowLeft}', 2],
    ['{Home}', 0],
  ] as const) {
    await userEvent.keyboard(key);

    await expect.poll(() => element.selectedIndex).toBe(expected);
    expect(document.activeElement).toBe(tabs[expected]);
  }
});

it('takes only the arrow keys along its own axis, leaving the others to the page', async () => {
  const {element, tabs} = await strip();
  const {userEvent} = await import('vite-plus/test/browser');
  const spacer = document.createElement('div');
  spacer.style.blockSize = '300vh';
  document.body.append(spacer);
  window.scrollTo(0, 0);

  tabs[0]!.focus();
  await userEvent.keyboard('{ArrowDown}');

  await expect.poll(() => window.scrollY).toBeGreaterThan(0);
  expect(element.selectedIndex).toBe(0);

  element.setAttribute('placement', 'inline-start');
  await element.updateComplete;
  tabs[0]!.focus();
  await userEvent.keyboard('{ArrowDown}');

  await expect.poll(() => element.selectedIndex).toBe(1);
  expect(document.activeElement).toBe(tabs[1]);

  await userEvent.keyboard('{ArrowRight}');
  expect(element.selectedIndex).toBe(1);
});

it('tabs from the selected tab into its panel and back', async () => {
  const {element, tabs, slottedPanels} = await strip();
  const {userEvent} = await import('vite-plus/test/browser');

  element.selectedIndex = 1;
  await element.updateComplete;
  tabs[1]!.focus();

  await userEvent.keyboard('{Tab}');
  expect(document.activeElement).toBe(slottedPanels[1]);

  await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
  expect(document.activeElement).toBe(tabs[1]);
});

it('scrolls its panels inside a host that was given a height', async () => {
  const tabs = await fixture('display: block; block-size: 300px;');
  const region = panels(tabs);

  expect(Math.round(region.getBoundingClientRect().height)).toBeLessThanOrEqual(
    300
  );
  expect(region.scrollHeight).toBeGreaterThan(region.clientHeight);

  region.scrollTop = 500;
  expect(region.scrollTop).toBeGreaterThan(0);
});

it('grows with its panels under a host that was not', async () => {
  const tabs = await fixture('display: block;');
  const region = panels(tabs);

  expect(region.scrollHeight).toBe(region.clientHeight);
  expect(tabs.getBoundingClientRect().height).toBeGreaterThan(800);
});

it('weights the selected tab the same as its reserved label width', async () => {
  const tabs = await fixture('display: block;');
  const tab = tabs.querySelector<HTMLElement>('craft-tab')!;
  const label = tab.shadowRoot!.querySelector<HTMLElement>('.tab__label')!;

  expect(tab.hasAttribute('selected')).toBe(true);
  expect(getComputedStyle(tab).fontWeight).toBe(
    getComputedStyle(label, '::after').fontWeight
  );
  expect(getComputedStyle(tab).fontWeight).not.toBe('700');
});

it('scrolls its panels from the keyboard, leaving the strip in place', async () => {
  const tabs = await fixture('display: block; block-size: 300px;');
  const region = panels(tabs);
  const panel = tabs.querySelector<HTMLElement>('[slot="panel"]')!;
  const strip = tabs.shadowRoot!.querySelector<HTMLElement>('[part="strip"]')!;
  const stripTop = strip.getBoundingClientRect().top;

  expect(panel.tabIndex).toBe(0);

  panel.focus();
  const {userEvent} = await import('vite-plus/test/browser');
  await userEvent.keyboard('{PageDown}');

  // The browser's own key scrolling is smooth, so it lands a frame or two on.
  await expect.poll(() => region.scrollTop).toBeGreaterThan(0);
  expect(strip.getBoundingClientRect().top).toBe(stripTop);
});

/** A surface in the given theme, for measuring contrast against. */
function surface(theme: string): HTMLElement {
  const wrapper = document.createElement('div');
  wrapper.dataset.theme = theme;
  wrapper.style.backgroundColor = 'var(--c-surface-default)';
  wrapper.style.padding = '2rem';
  document.body.append(wrapper);

  return wrapper;
}

it('keeps a focused panel’s ring inside the scrolling panel region', async () => {
  const tabs = await fixture('display: block; block-size: 300px;');
  const region = panels(tabs);
  const panel = tabs.querySelector<HTMLElement>('[slot="panel"]')!;
  const {userEvent} = await import('vite-plus/test/browser');

  await expect.poll(() => panel.getAttribute('role')).toBe('tabpanel');
  tabs.querySelector<HTMLElement>('craft-tab')!.focus();
  await userEvent.keyboard('{Tab}');

  expect(document.activeElement).toBe(panel);
  expect(panel.matches(':focus-visible')).toBe(true);

  const style = getComputedStyle(panel);
  const reach =
    parseFloat(style.outlineOffset) + parseFloat(style.outlineWidth);
  const ring = panel.getBoundingClientRect();
  const clip = region.getBoundingClientRect();

  expect(style.outlineStyle).not.toBe('none');
  expect(ring.top - reach).toBeGreaterThanOrEqual(clip.top);
  expect(ring.left - reach).toBeGreaterThanOrEqual(clip.left);
  expect(ring.right + reach).toBeLessThanOrEqual(clip.right);
});

describe.each(themes)('in the %s theme', (theme) => {
  it('rings a keyboard-focused tab at 3:1 against the surface', async () => {
    const wrapper = surface(theme);
    const {tabs} = await strip({parent: wrapper});
    const {userEvent} = await import('vite-plus/test/browser');

    await userEvent.keyboard('{Tab}');

    const tab = tabs[0]!;
    const style = getComputedStyle(tab);

    expect(document.activeElement).toBe(tab);
    expect(style.outlineStyle).toBe('solid');
    expect(parseFloat(style.outlineWidth)).toBeGreaterThanOrEqual(2);
    expect(
      contrast(style.outlineColor, getComputedStyle(wrapper).backgroundColor)
    ).toBeGreaterThanOrEqual(3);
  });

  it.each([
    {kind: 'text', icons: false, placement: 'block-start'},
    {kind: 'text', icons: false, placement: 'inline-start'},
    {kind: 'icon', icons: true, placement: 'block-start'},
    {kind: 'icon', icons: true, placement: 'inline-start'},
  ])(
    'marks the selected $kind tab ($placement) with a bar at 3:1, and only that tab',
    async ({icons, placement}) => {
      const wrapper = surface(theme);
      const {tabs} = await strip({parent: wrapper, icons, attrs: {placement}});
      const background = getComputedStyle(wrapper).backgroundColor;
      const bar = (tab: HTMLElement) => getComputedStyle(tab, '::after');

      await expect.poll(() => tabs[0]!.hasAttribute('selected')).toBe(true);

      const selected = bar(tabs[0]!);
      expect(parseFloat(selected.width)).toBeGreaterThan(0);
      expect(parseFloat(selected.height)).toBeGreaterThan(0);
      expect(
        contrast(selected.backgroundColor, background)
      ).toBeGreaterThanOrEqual(3);

      expect(bar(tabs[1]!).backgroundColor).toBe('rgba(0, 0, 0, 0)');
    }
  );

  it('marks the selected fill tab with a border at 3:1 against the track, and only that tab', async () => {
    const wrapper = surface(theme);
    const {element, tabs} = await strip({
      parent: wrapper,
      attrs: {appearance: 'fill'},
    });

    await expect.poll(() => tabs[0]!.hasAttribute('selected')).toBe(true);

    const track = getComputedStyle(
      element.shadowRoot!.querySelector('[part="strip"]')!
    ).backgroundColor;
    const selected = getComputedStyle(tabs[0]!);

    expect(parseFloat(selected.borderTopWidth)).toBeGreaterThanOrEqual(1);
    expect(contrast(selected.borderTopColor, track)).toBeGreaterThanOrEqual(3);
    expect(getComputedStyle(tabs[1]!).borderTopColor).toBe('rgba(0, 0, 0, 0)');
  });

  it.each<{appearance: string; attrs: Record<string, string>}>([
    {appearance: 'default', attrs: {}},
    {appearance: 'fill', attrs: {appearance: 'fill'}},
  ])(
    'keeps a hovered tab’s label at 4.5:1 on its fill ($appearance appearance)',
    async ({attrs}) => {
      await expectReadableOnHover(
        async (parent) => {
          const {tabs} = await strip({parent, attrs});
          await expect.poll(() => tabs[0]!.hasAttribute('selected')).toBe(true);

          return tabs[1]!;
        },
        {theme, surfaces: ['default', 'raised', 'sunken', 'overlay']}
      );
    }
  );
});

/** Whether a 24px circle centered on `rect` stays clear of every other target. */
function clearOfOthers(rect: DOMRect, others: DOMRect[]): boolean {
  const x = rect.left + rect.width / 2;
  const y = rect.top + rect.height / 2;

  return others.every((other) => {
    const dx = Math.max(other.left - x, 0, x - other.right);
    const dy = Math.max(other.top - y, 0, y - other.bottom);

    return Math.hypot(dx, dy) >= 12;
  });
}

describe.each(['block-start', 'inline-start'])('placed at %s', (placement) => {
  it.each([...sizes])(
    'gives every %s tab a 24px target, or room around it',
    async (size) => {
      const {tabs} = await strip({attrs: {placement, size}});
      const rects = tabs.map((tab) => tab.getBoundingClientRect());

      rects.forEach((rect, index) => {
        const bigEnough = rect.width >= 24 && rect.height >= 24;
        const others = rects.filter((_, other) => other !== index);

        expect(
          bigEnough || clearOfOthers(rect, others),
          `tab ${index}: ${rect.width}×${rect.height}`
        ).toBe(true);
      });
    }
  );
});

/** A strip driving three panels it doesn't slot, placed straight after it. */
async function externalStrip(): Promise<{
  element: Strip;
  tabs: HTMLElement[];
  sections: HTMLElement[];
}> {
  const element = document.createElement('craft-tabs') as Strip;
  element.setAttribute('label', 'Tabs');
  const sections: HTMLElement[] = [];

  for (let index = 0; index < 3; index++) {
    const tab = document.createElement('craft-tab');
    tab.slot = 'tab';
    tab.setAttribute('controls', `external-panel-${index}`);
    tab.textContent = `Tab ${index}`;
    element.append(tab);

    const section = document.createElement('section');
    section.id = `external-panel-${index}`;
    section.textContent = `Panel ${index}`;
    sections.push(section);
  }

  document.body.append(element, ...sections);
  await element.updateComplete;

  const tabs = [...element.querySelectorAll<HTMLElement>('craft-tab')];
  await expect.poll(() => tabs[0]!.getAttribute('role')).toBe('tab');

  return {element, tabs, sections};
}

it('leaves no gap below the strip when its panels are elsewhere', async () => {
  const {element} = await externalStrip();
  const strip = element.shadowRoot!.querySelector('[part="strip"]')!;

  expect(element.getBoundingClientRect().height).toBe(
    strip.getBoundingClientRect().height
  );
});

it('keeps the gap between the strip and panels it holds', async () => {
  const tabs = await fixture('display: block;');
  const strip = tabs.shadowRoot!.querySelector('[part="strip"]')!;

  expect(
    panels(tabs).getBoundingClientRect().top -
      strip.getBoundingClientRect().bottom
  ).toBeGreaterThan(0);
});

it('moves the selection to the first tab when the selected slotted tab is removed', async () => {
  const {element, tabs, slottedPanels} = await strip();

  element.selectedIndex = 2;
  await element.updateComplete;
  tabs[2]!.remove();
  slottedPanels[2]!.remove();

  await expect.poll(() => element.selectedIndex).toBe(0);
  await expect.poll(() => tabs[0]!.getAttribute('aria-selected')).toBe('true');
  expect(getComputedStyle(slottedPanels[0]!).display).not.toBe('none');
});

it('hides the panel left behind when the selected slotted tab is removed without it', async () => {
  const {element, tabs, slottedPanels} = await strip();

  element.selectedIndex = 2;
  await element.updateComplete;
  tabs[2]!.remove();

  await expect.poll(() => element.selectedIndex).toBe(0);
  await expect
    .poll(() => slottedPanels.map((panel) => panel.hasAttribute('selected')))
    .toEqual([true, false, false]);
  expect(
    slottedPanels.map((panel) => getComputedStyle(panel).display !== 'none')
  ).toEqual([true, false, false]);
});

it('wires up a slotted panel that replaces one whose tab stays', async () => {
  const {element, tabs, slottedPanels} = await strip();

  const replacement = document.createElement('div');
  replacement.slot = 'panel';
  replacement.textContent = 'New panel 0';
  slottedPanels[0]!.replaceWith(replacement);

  await expect.poll(() => replacement.getAttribute('role')).toBe('tabpanel');
  expect(tabs[0]!.getAttribute('aria-controls')).toBe(replacement.id);
  expect(replacement.getAttribute('aria-labelledby')).toBe(tabs[0]!.id);
  expect(element.selectedIndex).toBe(0);
  expect(getComputedStyle(replacement).display).not.toBe('none');
});

it('moves the selection to the first tab when the selected external tab is removed', async () => {
  const {element, tabs, sections} = await externalStrip();

  element.selectedIndex = 2;
  await element.updateComplete;
  tabs[2]!.remove();
  sections[2]!.remove();

  await expect.poll(() => element.selectedIndex).toBe(0);
  await expect.poll(() => tabs[0]!.getAttribute('aria-selected')).toBe('true');
  expect(sections[0]!.classList.contains('hidden')).toBe(false);
});

it('still switches external tabs after being moved elsewhere in the document', async () => {
  const {element, tabs} = await externalStrip();
  const elsewhere = document.createElement('div');
  document.body.append(elsewhere);

  elsewhere.append(element);
  tabs[2]!.click();

  await expect.poll(() => element.selectedIndex).toBe(2);
});

const OVERFLOW_LABELS = [
  'Content',
  'Metadata',
  'Search Engine Optimization',
  'Social Sharing',
  'Advanced Settings',
  'Permissions',
];

async function overflowingStrip(width: string): Promise<{
  container: HTMLElement;
  element: Strip;
  tabs: HTMLElement[];
  menu: HTMLElement & {open: boolean};
}> {
  const container = document.createElement('div');
  container.style.inlineSize = width;
  const element = document.createElement('craft-tabs') as Strip;
  element.setAttribute('label', 'Tabs');

  for (const label of OVERFLOW_LABELS) {
    const tab = document.createElement('craft-tab');
    tab.slot = 'tab';
    tab.textContent = label;
    const panel = document.createElement('div');
    panel.slot = 'panel';
    panel.textContent = label;
    element.append(tab, panel);
  }

  container.append(element);
  document.body.append(container);
  await element.updateComplete;

  return {
    container,
    element,
    tabs: [...element.querySelectorAll<HTMLElement>('craft-tab')],
    menu: element.shadowRoot!.querySelector('[part="overflow-menu"]')!,
  };
}

it('keeps focus on the tab End selects in an overflowing strip', async () => {
  const {element, tabs} = await overflowingStrip('26rem');
  const {userEvent} = await import('vite-plus/test/browser');
  await expect.poll(() => tabs.some((tab) => tab.hidden)).toBe(true);

  tabs[0]!.focus();
  await userEvent.keyboard('{End}');
  await element.updateComplete;

  const selected = tabs[element.selectedIndex]!;
  expect(selected.hidden).toBe(false);
  expect(document.activeElement).toBe(selected);
});

describe('after it is moved in the document', () => {
  beforeEach(() => {
    window.history.replaceState(null, '', window.location.pathname);
  });

  it('selects an external tab on click and follows the hash', async () => {
    const {element, tabs, sections} = await externalStrip();
    const target = document.createElement('div');
    document.body.append(target);
    target.append(element, ...sections);
    await element.updateComplete;

    tabs[1]!.click();
    await expect.poll(() => element.selectedIndex).toBe(1);
    expect(sections[1]!.classList.contains('hidden')).toBe(false);

    window.history.replaceState(null, '', '#external-panel-2');
    window.dispatchEvent(new HashChangeEvent('hashchange'));
    await expect.poll(() => element.selectedIndex).toBe(2);
  });

  it('collapses the tabs that no longer fit', async () => {
    const {element, tabs} = await overflowingStrip('80rem');
    await new Promise((resolve) => requestAnimationFrame(resolve));
    expect(tabs.some((tab) => tab.hidden)).toBe(false);

    const narrow = document.createElement('div');
    narrow.style.inlineSize = '20rem';
    document.body.append(narrow);
    narrow.append(element);

    await expect.poll(() => tabs.some((tab) => tab.hidden)).toBe(true);
  });
});

it('keeps focus in the open overflow menu while the strip resizes', async () => {
  const {container, tabs, menu} = await overflowingStrip('26rem');
  const {userEvent} = await import('vite-plus/test/browser');
  await expect.poll(() => tabs.some((tab) => tab.hidden)).toBe(true);
  const collapsed = tabs.filter((tab) => tab.hidden).length;

  await userEvent.click(menu.querySelector('[slot="invoker"]')!);
  await expect
    .poll(() => menu.querySelectorAll('craft-action-item').length)
    .toBe(collapsed);
  const item = menu.querySelector<HTMLElement>('craft-action-item')!;
  item.focus();
  expect(item.matches(':focus-within')).toBe(true);

  container.style.inlineSize = 'calc(26rem + 1px)';
  for (let frame = 0; frame < 3; frame++) {
    await new Promise((resolve) => requestAnimationFrame(resolve));
  }

  expect(tabs.filter((tab) => tab.hidden).length).toBe(collapsed);
  expect(menu.open).toBe(true);
  expect(item.isConnected).toBe(true);
  expect(item.matches(':focus-within')).toBe(true);
});

it('keeps its overflow menu’s events inside the strip', async () => {
  const {element, tabs, menu} = await overflowingStrip('26rem');
  const {userEvent} = await import('vite-plus/test/browser');
  const escaped: string[] = [];
  const events = [
    'craft-show',
    'craft-hide',
    'craft-after-show',
    'craft-after-hide',
    'craft-select',
  ];
  const record = (event: Event) => escaped.push(event.type);
  events.forEach((type) => document.addEventListener(type, record));

  try {
    await expect.poll(() => tabs.some((tab) => tab.hidden)).toBe(true);
    const target = tabs.filter((tab) => tab.hidden).at(-1)!;

    await userEvent.click(menu.querySelector('[slot="invoker"]')!);
    await expect.poll(() => menu.open).toBe(true);
    const item = [...menu.querySelectorAll('craft-action-item')].find(
      (el) => el.textContent?.trim() === target.textContent
    )!;
    await userEvent.click(item);
    await expect.poll(() => menu.open).toBe(false);
    await expect.poll(() => tabs.indexOf(target)).toBe(element.selectedIndex);
    await new Promise((resolve) => requestAnimationFrame(resolve));

    expect(escaped).toEqual([]);
  } finally {
    events.forEach((type) => document.removeEventListener(type, record));
  }
});

it('truncates the selected tab’s label when it alone is too wide for the strip', async () => {
  const {element, tabs, menu} = await overflowingStrip('12rem');
  tabs[1]!.textContent = 'An exceptionally long tab label that never fits';
  element.selectedIndex = 1;
  await expect.poll(() => tabs[0]!.hidden).toBe(true);

  const selected = tabs[1]!.getBoundingClientRect();
  const text = tabs[1]!.shadowRoot!.querySelector<HTMLElement>('.tab__text')!;

  expect(selected.right).toBeLessThanOrEqual(
    menu.getBoundingClientRect().left + 0.5
  );
  expect(text.scrollWidth).toBeGreaterThan(text.clientWidth);
});

/** How far the first tab's label starts from the strip's leading edge. */
function firstLabelInset(element: HTMLElement): number {
  const range = document.createRange();
  range.selectNodeContents(element.querySelector('craft-tab')!);
  const label = range.getBoundingClientRect();
  const host = element.getBoundingClientRect();

  return getComputedStyle(element).direction === 'rtl'
    ? host.right - label.right
    : label.left - host.left;
}

it.each<{attrs: Record<string, string>}>([
  {attrs: {}},
  {attrs: {placement: 'block-end'}},
  {attrs: {dir: 'rtl'}},
])(
  'starts the first label at the strip’s leading edge ($attrs)',
  async ({attrs}) => {
    const {element, tabs} = await strip({attrs});

    // The tab is padded, so a flush label means the strip took the padding back.
    expect(
      parseFloat(getComputedStyle(tabs[0]!).paddingInlineStart)
    ).toBeGreaterThan(4);
    expect(firstLabelInset(element)).toBeCloseTo(0, 0);
  }
);

it.each<Record<string, string>>([{appearance: 'fill'}, {'equal-width': ''}])(
  'keeps the first tab’s padding when the tabs aren’t a plain row ($0)',
  async (attrs) => {
    const {element} = await strip({attrs});

    expect(firstLabelInset(element)).toBeGreaterThan(4);
  }
);
