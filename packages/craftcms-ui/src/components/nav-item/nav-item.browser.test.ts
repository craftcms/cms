import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {contrast} from '../../../test/contrast';
import type CraftNavItem from './nav-item.js';
import {flyoutHoverIntent} from '@src/utilities/hover-intent.js';
import './nav-item.js';
import '../nav-list/nav-list.js';
import '../../styles/cp.css';

beforeEach(() => {
  document.body.innerHTML = '';
});

const hoverTiming = {...flyoutHoverIntent.options};

afterEach(() => {
  document.body.innerHTML = '';
  flyoutHoverIntent.reset();
  flyoutHoverIntent.options = {...hoverTiming};
  vi.useRealTimers();
});

it('aligns group headings when a nested plugin has a slotted icon', async () => {
  document.body.innerHTML = `
    <craft-nav-list>
      <craft-nav-item group>System</craft-nav-item>
      <craft-nav-item group>
        Plugins
        <craft-nav-list slot="subnav">
          <craft-nav-item href="/admin/settings/plugins/test-plugin">
            Test Plugin <craft-icon slot="icon"></craft-icon>
          </craft-nav-item>
        </craft-nav-list>
      </craft-nav-item>
    </craft-nav-list>
  `;

  const [system, plugins] = [
    ...document.querySelectorAll<CraftNavItem>('craft-nav-item[group]'),
  ] as [CraftNavItem, CraftNavItem];
  await Promise.all([system.updateComplete, plugins.updateComplete]);

  const labelX = (item: CraftNavItem) =>
    item
      .shadowRoot!.querySelector('.nav-item__action-item')!
      .getBoundingClientRect().left;

  expect(labelX(plugins)).toBeCloseTo(labelX(system), 1);
});

it('truncates a label with a long unbroken word to the nav width', async () => {
  const fileName = 'Summer_Exhibition_Poster_Final_Version_2026.jpg';
  document.body.innerHTML = `
    <craft-nav-list style="display: block; inline-size: 216px">
      <craft-nav-item href="/admin/settings" icon="gear">${fileName}</craft-nav-item>
      <craft-nav-item href="/admin/assets">${fileName}</craft-nav-item>
    </craft-nav-list>
  `;

  const list = document.querySelector('craft-nav-list')!;
  const items = [...document.querySelectorAll<CraftNavItem>('craft-nav-item')];
  await Promise.all(items.map((item) => item.updateComplete));

  const listBox = list.getBoundingClientRect();
  for (const item of items) {
    const row = item.shadowRoot!.querySelector<HTMLElement>('.nav-item')!;
    const label = item.shadowRoot!.querySelector<HTMLElement>(
      '.nav-item__action-item'
    )!;
    expect(row.getBoundingClientRect().right).toBeLessThanOrEqual(
      listBox.right + 0.5
    );
    expect(row.scrollWidth).toBeLessThanOrEqual(row.clientWidth);
    // The label is clipped, not pushed past the row.
    expect(label.scrollWidth).toBeGreaterThan(label.clientWidth);
    expect(getComputedStyle(label).textOverflow).toBe('ellipsis');
  }
});

/** A collapsed item with a subnav, so it renders both an icon and a chevron. */
async function railFixture(): Promise<CraftNavItem> {
  const list = document.createElement('craft-nav-list');
  const item = document.createElement('craft-nav-item') as CraftNavItem;
  item.setAttribute('icon', 'gear');
  item.setAttribute('href', '/admin/graphql');
  item.setAttribute('icon-only', '');
  item.append(document.createTextNode('GraphQL'));

  const subnav = document.createElement('craft-nav-list');
  subnav.slot = 'subnav';
  const child = document.createElement('craft-nav-item');
  child.setAttribute('href', '/admin/graphql/schemas');
  child.textContent = 'Schemas';
  subnav.append(child);
  item.append(subnav);

  list.append(item);
  document.body.append(list);
  await item.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));
  return item;
}

/**
 * The box `craft-icon` gives itself, which is what decides how big the glyph
 * inside it comes out — measured rather than the svg, which is fetched and so
 * may never arrive in a test.
 */
function iconBox(root: ParentNode, selector: string) {
  const icon = root.querySelector(selector)!;
  const {width, height} = icon.getBoundingClientRect();

  return {width, height, fontSize: getComputedStyle(icon).fontSize};
}

it('lines the collapsed chevron up with the icon it replaces', async () => {
  const item = await railFixture();
  const shadow = item.shadowRoot!;
  const center = (rect: DOMRect) => [
    Math.round(rect.x + rect.width / 2),
    Math.round(rect.y + rect.height / 2),
  ];

  const row = shadow.querySelector('.nav-item--icon')!.getBoundingClientRect();
  const toggle = shadow
    .querySelector('.rail-toggle craft-button')!
    .getBoundingClientRect();

  // The chevron takes the icon's place on focus, and the focus ring is drawn
  // on the button — so a box that doesn't match the row's makes the swap read
  // as the row resizing. The row's box includes a transparent border, which is
  // what the two used to differ by.
  expect(center(toggle)).toEqual(center(row));
  expect(toggle.width).toBeCloseTo(row.width, 1);
  expect(toggle.height).toBeCloseTo(row.height, 1);
});

it('draws the same focus ring on the row and on its chevron', async () => {
  const item = await railFixture();
  const shadow = item.shadowRoot!;
  const row = shadow.querySelector<HTMLElement>('.nav-item--icon')!;
  const toggle = shadow.querySelector<HTMLElement>(
    '.rail-toggle craft-button'
  )!;

  const ring = (el: HTMLElement) => {
    el.focus();
    const {outlineWidth, outlineOffset, outlineColor} = getComputedStyle(el);
    return {outlineWidth, outlineOffset, outlineColor};
  };

  const rowRing = ring(row);

  // Not the browser's default: the row is the focusable element when
  // collapsed, and nothing in the stylesheet used to match it — so it fell
  // through to a ring of a different width and offset than craft-button's.
  expect(rowRing.outlineWidth).toBe('2px');
  expect(ring(toggle)).toEqual(rowRing);
});

it('fills the chevron while it’s focused into view', async () => {
  const item = await railFixture();
  const toggle = item.shadowRoot!.querySelector<HTMLElement>(
    '.rail-toggle craft-button'
  )!;

  toggle.focus();

  expect(getComputedStyle(toggle).backgroundColor).not.toBe('rgba(0, 0, 0, 0)');
});

it('draws the chevron at the same size as the icon it replaces', async () => {
  const item = await railFixture();
  const shadow = item.shadowRoot!;

  const icon = iconBox(shadow, 'craft-icon.nav-icon');
  const chevron = iconBox(shadow, '.rail-toggle craft-icon');

  // Both are sized off their own font-size, and craft-button shrinks whatever
  // it contains — so this guards the em chain as much as the final number.
  expect(icon.height).toBeGreaterThan(0);
  expect(chevron.fontSize).toBe(icon.fontSize);
  expect(chevron.height).toBeCloseTo(icon.height, 1);
  expect(chevron.width).toBeCloseTo(icon.width, 1);
});

/**
 * An expanded parent with an icon, open on a subnav of two icon-less children:
 * one plain, one the page you're on.
 */
async function subnavFixture() {
  const list = document.createElement('craft-nav-list');
  list.style.width = '300px';
  const parent = document.createElement('craft-nav-item') as CraftNavItem;
  parent.setAttribute('icon', 'newspaper');
  parent.setAttribute('href', '/admin/entries');
  parent.setAttribute('active', '');
  parent.append(document.createTextNode('Entries'));

  const subnav = document.createElement('craft-nav-list');
  subnav.slot = 'subnav';
  const plain = document.createElement('craft-nav-item') as CraftNavItem;
  plain.setAttribute('href', '/admin/entries/all');
  plain.textContent = 'All entries';
  const current = document.createElement('craft-nav-item') as CraftNavItem;
  current.setAttribute('href', '/admin/entries/singles');
  current.setAttribute('active', '');
  current.setAttribute('current', '');
  current.textContent = 'Singles';
  subnav.append(plain, current);
  parent.append(subnav);

  list.append(parent);
  document.body.append(list);
  await Promise.all(
    [parent, plain, current].map((item) => item.updateComplete)
  );
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));

  return {parent, plain, current};
}

const labelLeft = (item: CraftNavItem) =>
  item
    .shadowRoot!.querySelector('.nav-item__action-item')!
    .getBoundingClientRect().left;

it('lines a subnav label up with its parent label', async () => {
  const {parent, plain, current} = await subnavFixture();

  // A selected row draws a border and an unselected one doesn't, so a
  // difference of a pixel here would move with the selection.
  expect(labelLeft(plain)).toBeCloseTo(labelLeft(parent), 0);
  expect(labelLeft(current)).toBeCloseTo(labelLeft(parent), 0);
});

it('leaves an open subnav’s toggle unfilled, tinted as any while hovered and pressed', async () => {
  const {parent} = await subnavFixture();
  const toggle = parent.shadowRoot!.querySelector<
    HTMLElement & {active: boolean; updateComplete: Promise<unknown>}
  >('craft-button.subnav-toggle')!;

  expect(toggle.getAttribute('aria-expanded')).toBe('true');
  expect(getComputedStyle(toggle).backgroundColor).toBe('rgba(0, 0, 0, 0)');

  const {userEvent} = await import('vite-plus/test/browser');
  await userEvent.hover(toggle);

  expect(getComputedStyle(toggle).backgroundColor).toMatch(/\/ 0\.05\)$/);

  toggle.active = true;
  await toggle.updateComplete;

  expect(getComputedStyle(toggle).backgroundColor).toMatch(/\/ 0\.12\)$/);
});

const pressEvents = ['mousedown', 'mouseup', 'click', 'keydown', 'keyup'];

async function lentActionFixture() {
  const item = document.createElement('craft-nav-item') as CraftNavItem;
  item.setAttribute('icon', 'newspaper');
  item.setAttribute('href', '/admin/entries');
  item.append(document.createTextNode('Entries'));
  const gear = document.createElement('button');
  gear.type = 'button';
  gear.slot = 'actions';
  gear.setAttribute('aria-label', 'Customize sources');
  item.append(gear);
  document.body.append(item);
  await item.updateComplete;

  let opened = 0;
  const reachedRow: string[] = [];
  gear.addEventListener('click', () => opened++);
  for (const type of pressEvents) {
    item.addEventListener(type, (event) =>
      reachedRow.push(
        event instanceof KeyboardEvent ? `${type}:${event.key}` : type
      )
    );
  }

  return {gear, reachedRow, opened: () => opened};
}

it("keeps a lent control's pointer press from reaching the row", async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const {gear, reachedRow, opened} = await lentActionFixture();

  await userEvent.click(gear);

  expect(opened()).toBe(1);
  expect(document.activeElement).toBe(gear);
  expect(reachedRow).toEqual([]);
});

it("keeps a lent control's keyboard activation from reaching the row", async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const {gear, reachedRow, opened} = await lentActionFixture();

  gear.focus();
  await userEvent.keyboard('{Enter}');
  await userEvent.keyboard(' ');
  await userEvent.keyboard('{Escape}');

  expect(opened()).toBe(2);
  expect(reachedRow).toEqual(['keydown:Escape', 'keyup:Escape']);
});

// CpLink puts Inertia's Link handlers on the host, which visit on Enter's
// keyup — so the chevron has to keep its own presses from reaching them.
it('points its flyout chevron toward the flyout in right-to-left layouts', async () => {
  document.documentElement.dir = 'rtl';
  try {
    const item = await railFixture();
    const chevron = item.shadowRoot!.querySelector('.flyout-indicator')!;

    expect(getComputedStyle(chevron).scale).toBe('-1 1');
  } finally {
    document.documentElement.removeAttribute('dir');
  }
});

it('opens the flyout from its chevron instead of following the link', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const item = await railFixture();
  const toggle = item.shadowRoot!.querySelector<HTMLElement>(
    '.rail-toggle craft-button'
  )!;
  const reachedRow: string[] = [];
  for (const type of pressEvents) {
    item.addEventListener(type, (event) =>
      reachedRow.push(
        event instanceof KeyboardEvent ? `${type}:${event.key}` : type
      )
    );
  }

  // The hover intent is shared by every item, so earlier tests can leave it
  // holding state that would delay the open.
  flyoutHoverIntent.reset();

  toggle.focus();
  await userEvent.keyboard('{Enter}');
  await item.updateComplete;

  expect(item.flyoutOpen).toBe(true);

  await userEvent.keyboard(' ');
  await item.updateComplete;

  expect(item.flyoutOpen).toBe(false);
  expect(reachedRow).toEqual([]);
});

it('keeps the flyout open while Tab and Shift+Tab move through its subnav', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const item = await railFixture();
  const second = document.createElement('craft-nav-item');
  second.setAttribute('href', '/admin/graphql/tokens');
  second.textContent = 'Tokens';
  item.querySelector('[slot="subnav"]')!.append(second);
  const [schemas, tokens] = item.querySelectorAll<HTMLElement>(
    '[slot="subnav"] craft-nav-item'
  );
  flyoutHoverIntent.reset();

  item
    .shadowRoot!.querySelector<HTMLElement>('.rail-toggle craft-button')!
    .focus();
  await userEvent.keyboard('{Enter}');
  await item.updateComplete;
  schemas!.focus();
  await userEvent.keyboard('{Tab}');
  await item.updateComplete;

  expect(document.activeElement).toBe(tokens);
  expect(item.flyoutOpen).toBe(true);

  await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
  await item.updateComplete;

  expect(document.activeElement).toBe(schemas);
  expect(item.flyoutOpen).toBe(true);
});

it('keeps the flyout open when Shift+Tab returns from its subnav to its chevron', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const item = await railFixture();
  const schemas = item.querySelector<HTMLElement>(
    '[slot="subnav"] craft-nav-item'
  )!;
  const chevron = item.shadowRoot!.querySelector<HTMLElement>(
    '.rail-toggle craft-button'
  )!;
  flyoutHoverIntent.reset();

  chevron.focus();
  await userEvent.keyboard('{Enter}');
  await item.updateComplete;
  schemas.focus();
  await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
  await item.updateComplete;

  expect(item.shadowRoot!.activeElement).toBe(chevron);
  expect(item.flyoutOpen).toBe(true);
});

it('gives its flyout panel itself no role', async () => {
  const {page, userEvent} = await import('vite-plus/test/browser');
  const item = await railFixture();
  flyoutHoverIntent.reset();

  item
    .shadowRoot!.querySelector<HTMLElement>('.rail-toggle craft-button')!
    .focus();
  await userEvent.keyboard('{Enter}');
  await item.updateComplete;

  await expect.element(page.getByRole('link', {name: 'Schemas'})).toBeVisible();
  await expect.element(page.getByRole('dialog')).not.toBeInTheDocument();
});

/** A rail holding the page itself, with no subnav, beside a branch it's in. */
async function railPairFixture(): Promise<{
  leaf: CraftNavItem;
  branch: CraftNavItem;
}> {
  const list = document.createElement('craft-nav-list');

  const leaf = document.createElement('craft-nav-item') as CraftNavItem;
  leaf.setAttribute('icon', 'gauge');
  leaf.setAttribute('href', '/admin/dashboard');
  leaf.setAttribute('icon-only', '');
  leaf.setAttribute('active', '');
  leaf.setAttribute('current', '');
  leaf.append(document.createTextNode('Dashboard'));

  const branch = document.createElement('craft-nav-item') as CraftNavItem;
  branch.setAttribute('icon', 'gear');
  branch.setAttribute('href', '/admin/graphql');
  branch.setAttribute('icon-only', '');
  branch.setAttribute('active', '');
  branch.append(document.createTextNode('GraphQL'));

  const subnav = document.createElement('craft-nav-list');
  subnav.slot = 'subnav';
  const child = document.createElement('craft-nav-item');
  child.setAttribute('href', '/admin/graphql/schemas');
  child.textContent = 'Schemas';
  subnav.append(child);
  branch.append(subnav);

  list.append(leaf, branch);
  document.body.append(list);
  await leaf.updateComplete;
  await branch.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));
  return {leaf, branch};
}

it('marks a rail branch exactly as it marks the page itself', async () => {
  const {leaf, branch} = await railPairFixture();
  const row = (item: CraftNavItem) =>
    getComputedStyle(item.shadowRoot!.querySelector('.nav-item')!);

  const page = row(leaf);
  const inside = row(branch);

  expect(inside.backgroundColor).toBe(page.backgroundColor);
  expect(inside.borderColor).toBe(page.borderColor);
  expect(inside.color).toBe(page.color);
});

it('drops the trail bar from a rail branch', async () => {
  const {branch} = await railPairFixture();
  const bar = getComputedStyle(
    branch.shadowRoot!.querySelector('.nav-item')!,
    '::before'
  );

  expect(bar.content).toBe('none');
});

/** Two rail branches, the first flying out past the second's row. */
async function diagonalFixture(): Promise<{
  above: CraftNavItem;
  below: CraftNavItem;
}> {
  const list = document.createElement('craft-nav-list');

  const branch = (name: string, children: number) => {
    const item = document.createElement('craft-nav-item') as CraftNavItem;
    item.setAttribute('icon', 'gear');
    item.setAttribute('href', `/admin/${name}`);
    item.setAttribute('icon-only', '');
    item.append(document.createTextNode(name));

    const subnav = document.createElement('craft-nav-list');
    subnav.slot = 'subnav';

    for (let index = 0; index < children; index++) {
      const child = document.createElement('craft-nav-item');
      child.setAttribute('href', `/admin/${name}/${index}`);
      child.textContent = `${name} ${index}`;
      subnav.append(child);
    }

    item.append(subnav);

    return item;
  };

  const above = branch('above', 8);
  const below = branch('below', 2);

  list.append(above, below);
  document.body.append(list);
  await above.updateComplete;
  await below.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));

  return {above, below};
}

function movePointer(x: number, y: number) {
  document.dispatchEvent(
    new MouseEvent('pointermove', {clientX: x, clientY: y, bubbles: true})
  );
}

it('keeps a flyout open while the pointer cuts across a neighbor', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout', 'Date']});
  flyoutHoverIntent.reset();
  flyoutHoverIntent.options = {...flyoutHoverIntent.options, warmUpDelay: 0};

  const {above, below} = await diagonalFixture();
  const rowOf = (item: CraftNavItem) =>
    item.shadowRoot!.querySelector('.nav-item')!.getBoundingClientRect();

  const row = rowOf(above);
  above.dispatchEvent(new MouseEvent('mouseenter'));
  movePointer(row.left + row.width / 2, row.top + row.height / 2);
  await vi.advanceTimersByTimeAsync(0);
  await above.updateComplete;
  await above.shadowRoot!.querySelector('craft-popover')!.updateComplete;

  expect(above.flyoutOpen).toBe(true);

  const flyout = above
    .shadowRoot!.querySelector('.flyout')!
    .getBoundingClientRect();
  const neighbor = rowOf(below);

  // The safe area is the triangle out to the flyout's near edge, so this test
  // proves nothing unless the flyout really does open beside the row and reach
  // past the neighbor being cut across.
  expect(flyout.left).toBeGreaterThan(row.right);
  expect(neighbor.top).toBeGreaterThan(flyout.top);
  expect(neighbor.bottom).toBeLessThan(flyout.bottom);

  above.dispatchEvent(new MouseEvent('mouseleave'));
  movePointer(
    (row.right + flyout.left) / 2,
    neighbor.top + neighbor.height / 2
  );
  below.dispatchEvent(new MouseEvent('mouseenter'));
  await below.updateComplete;

  expect(above.flyoutOpen).toBe(true);
  expect(below.flyoutOpen).toBe(false);

  await vi.advanceTimersByTimeAsync(flyoutHoverIntent.options.closeDelay);

  expect(above.flyoutOpen).toBe(true);

  flyoutHoverIntent.reset();
});

/** Rail branches under group headings, as the main nav renders them. */
async function groupedFixture(): Promise<CraftNavItem> {
  const branch = (name: string, children: number) => {
    const item = document.createElement('craft-nav-item') as CraftNavItem;
    item.setAttribute('icon', 'gear');
    item.setAttribute('href', `/admin/${name}`);
    item.setAttribute('icon-only', '');
    item.append(document.createTextNode(name));

    const subnav = document.createElement('craft-nav-list');
    subnav.slot = 'subnav';

    for (let index = 0; index < children; index++) {
      const child = document.createElement('craft-nav-item');
      child.setAttribute('href', `/admin/${name}/${index}`);
      child.textContent = `${name} ${index}`;
      subnav.append(child);
    }

    item.append(subnav);

    return item;
  };

  const group = (label: string, items: CraftNavItem[]) => {
    const heading = document.createElement('craft-nav-item') as CraftNavItem;
    heading.setAttribute('group', '');
    heading.setAttribute('icon-only', '');
    heading.append(document.createTextNode(label));

    const subnav = document.createElement('craft-nav-list');
    subnav.slot = 'subnav';
    subnav.append(...items);
    heading.append(subnav);

    return heading;
  };

  const trigger = branch('above', 8);
  const neighbors = [branch('below', 2), branch('third', 2)];
  const groups = [group('Content', [trigger]), group('System', neighbors)];
  const list = document.createElement('craft-nav-list');

  list.append(...groups);
  document.body.append(list);
  await Promise.all(
    [...groups, trigger, ...neighbors].map((item) => item.updateComplete)
  );
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));

  return trigger;
}

it('keeps a flyout open when the pointer reaches it from across another group', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout', 'Date']});
  flyoutHoverIntent.reset();
  flyoutHoverIntent.options = {
    ...flyoutHoverIntent.options,
    warmUpDelay: 0,
    graceDelay: 10_000,
  };

  const {userEvent} = await import('vite-plus/test/browser');
  const trigger = await groupedFixture();

  // Real pointer moves, so the browser orders the enter and leave events.
  const moveTo = (x: number, y: number) =>
    userEvent.hover(document.documentElement, {
      position: {x: Math.round(x), y: Math.round(y)},
      force: true,
    });

  const row = trigger
    .shadowRoot!.querySelector('.nav-item')!
    .getBoundingClientRect();
  const from = {x: row.left + row.width / 2, y: row.top + row.height / 2};

  await moveTo(from.x, from.y);
  await vi.advanceTimersByTimeAsync(0);
  await trigger.updateComplete;
  await trigger.shadowRoot!.querySelector('craft-popover')!.updateComplete;

  expect(trigger.flyoutOpen).toBe(true);

  const target = trigger
    .querySelectorAll('craft-nav-item')[5]!
    .getBoundingClientRect();
  const to = {x: target.left + 20, y: target.top + target.height / 2};
  const steps = 12;

  for (let step = 1; step <= steps; step++) {
    await moveTo(
      from.x + ((to.x - from.x) * step) / steps,
      from.y + ((to.y - from.y) * step) / steps
    );
  }

  await vi.advanceTimersByTimeAsync(flyoutHoverIntent.options.closeDelay);

  expect(trigger.flyoutOpen).toBe(true);

  flyoutHoverIntent.reset();
});

it('renders a subnav and an icon added after it first renders, and drops them once removed', async () => {
  document.body.innerHTML = `
    <craft-nav-list><craft-nav-item href="/admin/settings">Settings</craft-nav-item></craft-nav-list>`;
  const item = document.querySelector<CraftNavItem>('craft-nav-item')!;
  await item.updateComplete;

  const subnav = document.createElement('craft-nav-list');
  subnav.slot = 'subnav';
  subnav.innerHTML = `<craft-nav-item href="/admin/settings/fields">Fields</craft-nav-item>`;
  const icon = document.createElement('craft-icon');
  icon.slot = 'icon';
  item.append(subnav, icon);

  await expect
    .poll(() => item.shadowRoot!.querySelector('.subnav slot[name="subnav"]'))
    .not.toBeNull();
  expect(item.shadowRoot!.querySelector('.subnav-toggle')).not.toBeNull();
  expect(item.shadowRoot!.querySelector('.nav-item__prefix')).not.toBeNull();

  subnav.remove();
  icon.remove();

  await expect.poll(() => item.shadowRoot!.querySelector('.subnav')).toBeNull();
  expect(item.shadowRoot!.querySelector('.subnav-toggle')).toBeNull();
  expect(item.shadowRoot!.querySelector('.nav-item__prefix')).toBeNull();
});

it('renames a rail item whose label text is edited in place', async () => {
  const item = await railFixture();
  const row = () =>
    item
      .shadowRoot!.querySelector('#item-' + item.id)!
      .getAttribute('aria-label');
  expect(row()).toBe('GraphQL');

  (item.firstChild as Text).data = 'GraphQL API';

  await expect.poll(row).toBe('GraphQL API');
});

it('keeps its flyout’s and tooltip’s events inside the item', async () => {
  const escaped: string[] = [];
  const events = [
    'craft-show',
    'craft-hide',
    'craft-after-show',
    'craft-after-hide',
  ];
  const record = (event: Event) =>
    escaped.push(`${event.type} from ${(event.target as Element).localName}`);
  events.forEach((type) => document.addEventListener(type, record));

  try {
    const branch = await railFixture();
    branch.flyoutOpen = true;
    await expect
      .poll(() => branch.shadowRoot!.querySelector('craft-popover')!.open)
      .toBe(true);
    branch.flyoutOpen = false;
    await expect
      .poll(() => branch.shadowRoot!.querySelector('craft-popover')!.open)
      .toBe(false);

    const leaf = document.createElement('craft-nav-item') as CraftNavItem;
    leaf.setAttribute('icon-only', '');
    leaf.textContent = 'Utilities';
    document.querySelector('craft-nav-list')!.append(leaf);
    await leaf.updateComplete;
    const tooltip = leaf.shadowRoot!.querySelector('craft-tooltip')!;
    await tooltip.updateComplete;
    await tooltip.show();
    await tooltip.hide();

    branch
      .querySelector('[slot="subnav"]')!
      .dispatchEvent(
        new CustomEvent('craft-show', {bubbles: true, composed: true})
      );

    expect(escaped).toEqual(['craft-show from craft-nav-list']);
  } finally {
    events.forEach((type) => document.removeEventListener(type, record));
  }
});

async function tabStrip(): Promise<CraftNavItem[]> {
  document.body.innerHTML = `
    <craft-nav-list appearance="tabs">
      <craft-nav-item href="/feeds" active current>Feeds</craft-nav-item>
      <craft-nav-item href="/logs">Logs</craft-nav-item>
    </craft-nav-list>
  `;

  const items = [...document.querySelectorAll<CraftNavItem>('craft-nav-item')];
  await Promise.all(items.map((item) => item.updateComplete));

  return items;
}

function row(item: CraftNavItem): HTMLElement {
  return item.shadowRoot!.querySelector('.nav-item')!;
}

function label(item: CraftNavItem): HTMLElement {
  return item.shadowRoot!.querySelector('.nav-item__action-item')!;
}

it('draws the current tab’s bar across its label and no further', async () => {
  const items = await tabStrip();
  const bar = getComputedStyle(row(items[0]!), '::after');
  const text = label(items[0]!).getBoundingClientRect();

  expect(parseFloat(bar.width)).toBeCloseTo(text.width, 0);
});

it('leaves a tab unfilled on hover, as a tab strip is', async () => {
  const items = await tabStrip();
  const {userEvent} = await import('vite-plus/test/browser');
  const transparent = 'rgba(0, 0, 0, 0)';

  await userEvent.hover(items[1]!);

  expect(getComputedStyle(row(items[1]!)).backgroundColor).toBe(transparent);
});

it('keeps a tab’s label at the edge of the strip, padding and all', async () => {
  const items = await tabStrip();

  items.forEach((item) => {
    const host = item.getBoundingClientRect();
    const text = label(item).getBoundingClientRect();

    expect(text.left - host.left).toBeLessThanOrEqual(1);
    expect(host.right - text.right).toBeLessThanOrEqual(1);
  });
});

describe.each(['light', 'dark'])('in the %s theme', (theme) => {
  async function strip(): Promise<{
    surface: HTMLElement;
    items: CraftNavItem[];
  }> {
    const surface = document.createElement('div');
    surface.dataset.theme = theme;
    surface.style.backgroundColor = 'var(--c-surface-default)';
    surface.style.padding = '2rem';
    surface.innerHTML = `
      <craft-nav-list appearance="tabs">
        <craft-nav-item href="/feeds" active current>Feeds</craft-nav-item>
        <craft-nav-item href="/logs">Logs</craft-nav-item>
      </craft-nav-list>
    `;
    document.body.append(surface);

    const items = [...surface.querySelectorAll<CraftNavItem>('craft-nav-item')];
    await Promise.all(items.map((item) => item.updateComplete));

    return {surface, items};
  }

  it('marks the current page in a tab strip with a bar at 3:1, and only that page', async () => {
    const {surface, items} = await strip();
    const background = getComputedStyle(surface).backgroundColor;
    const bar = (item: CraftNavItem) =>
      getComputedStyle(item.shadowRoot!.querySelector('.nav-item')!, '::after');

    await expect.poll(() => items[0]!.getAttribute('appearance')).toBe('tabs');

    const current = bar(items[0]!);

    expect(parseFloat(current.width)).toBeGreaterThan(0);
    expect(parseFloat(current.height)).toBeGreaterThan(0);
    expect(
      contrast(current.backgroundColor, background)
    ).toBeGreaterThanOrEqual(3);
    expect(bar(items[1]!).backgroundColor).toBe('rgba(0, 0, 0, 0)');
  });

  it('marks the current page in a tab strip by weight as well as color', async () => {
    const {items} = await strip();

    await expect.poll(() => items[0]!.getAttribute('appearance')).toBe('tabs');

    const weight = (item: CraftNavItem) =>
      parseFloat(
        getComputedStyle(item.shadowRoot!.querySelector('.nav-item')!)
          .fontWeight
      );

    expect(weight(items[0]!)).toBeGreaterThan(weight(items[1]!));
  });
});

/**
 * A nav with a top-level heading, a branch whose subnav is open and holds a
 * heading of its own, and the rows around them.
 */
async function rhythmFixture() {
  document.body.innerHTML = `
    <craft-nav-list style="width: 300px">
      <craft-nav-item group id="content">
        Content
        <craft-nav-list slot="subnav">
          <craft-nav-item href="/admin/dashboard" icon="gauge">Dashboard</craft-nav-item>
          <craft-nav-item href="/admin/users" icon="user" initial-state="open" id="users">
            Users
            <craft-nav-list slot="subnav">
              <craft-nav-item href="/admin/users/all">All users</craft-nav-item>
              <craft-nav-item group id="account">
                Account Type
                <craft-nav-list slot="subnav">
                  <craft-nav-item href="/admin/users/credentialed">Credentialed</craft-nav-item>
                </craft-nav-list>
              </craft-nav-item>
            </craft-nav-list>
          </craft-nav-item>
          <craft-nav-item href="/admin/graphql" icon="gear" id="graphql">GraphQL</craft-nav-item>
        </craft-nav-list>
      </craft-nav-item>
      <craft-nav-item group id="admin">
        Administration
        <craft-nav-list slot="subnav">
          <craft-nav-item href="/admin/settings" icon="gear" id="settings">Settings</craft-nav-item>
        </craft-nav-list>
      </craft-nav-item>
    </craft-nav-list>
  `;

  const items = [...document.querySelectorAll<CraftNavItem>('craft-nav-item')];
  await Promise.all(items.map((item) => item.updateComplete));
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));

  const row = (selector: string) =>
    document
      .querySelector<CraftNavItem>(selector)!
      .shadowRoot!.querySelector('.nav-item')!
      .getBoundingClientRect();
  const label = (selector: string) =>
    document
      .querySelector<CraftNavItem>(selector)!
      .shadowRoot!.querySelector('.nav-item__action-item')!
      .getBoundingClientRect();

  return {row, label};
}

it('sets off a section, a nested heading, and the row after an open subnav by whole spacing steps', async () => {
  const {row} = await rhythmFixture();
  const gap = (before: string, after: string) =>
    row(after).top - row(before).bottom;
  const rowGap = gap('[href="/admin/dashboard"]', '[href="/admin/users"]');
  // The tokens as laid out, so a missing one can't pass as zero.
  const step = (name: string) => {
    const probe = document.createElement('div');
    probe.style.width = `var(${name})`;
    document.body.append(probe);
    const width = probe.getBoundingClientRect().width;
    probe.remove();
    return width;
  };

  expect(rowGap).toBeGreaterThan(0);
  expect(step('--c-spacing-sm')).toBeGreaterThan(0);
  expect(step('--c-spacing-md')).toBeGreaterThan(step('--c-spacing-sm'));

  expect(gap('[href="/admin/users/all"]', '#account')).toBeCloseTo(
    rowGap + step('--c-spacing-sm'),
    0
  );
  expect(gap('[href="/admin/users/credentialed"]', '#graphql')).toBeCloseTo(
    rowGap + step('--c-spacing-md'),
    0
  );
  expect(gap('#graphql', '#admin')).toBeCloseTo(
    rowGap + step('--c-spacing-md'),
    0
  );
});

it('drops the space after a subnav once it closes', async () => {
  const {row} = await rhythmFixture();
  const users = document.querySelector<CraftNavItem>('#users')!;
  const gap = () => row('#graphql').top - row('[href="/admin/users"]').bottom;
  const rowGap =
    row('[href="/admin/users"]').top - row('[href="/admin/dashboard"]').bottom;

  // Open, the space is there to drop.
  expect(
    row('#graphql').top - row('[href="/admin/users/credentialed"]').bottom
  ).toBeGreaterThan(rowGap);

  users.toggleSubnav(new Event('click'));
  await users.updateComplete;

  await expect.poll(gap).toBeCloseTo(rowGap, 0);
});

describe.each(['light', 'dark'])('chevrons in the %s theme', (theme) => {
  async function sidebar() {
    const surface = document.createElement('div');
    surface.dataset.theme = theme;
    surface.style.backgroundColor = 'var(--c-surface-page)';
    // As CpSidebar sets it.
    surface.style.setProperty('--c-nav-item-color', 'var(--color-slate-700)');
    // As MainNav styles it.
    const chevronStyle = document.createElement('style');
    chevronStyle.textContent = `craft-nav-item::part(toggle-icon) {
      color: color-mix(in srgb, currentcolor 75%, transparent);
    }`;
    surface.style.width = '300px';
    surface.innerHTML = `
      <craft-nav-list>
        <craft-nav-item href="/admin/users" icon="user">
          Users
          <craft-nav-list slot="subnav">
            <craft-nav-item href="/admin/users/all">All users</craft-nav-item>
          </craft-nav-list>
        </craft-nav-item>
        <craft-nav-item href="/admin/settings" icon="gear" subnav-display="flyout">
          Settings
          <craft-nav-list slot="subnav">
            <craft-nav-item href="/admin/settings/general">General</craft-nav-item>
          </craft-nav-list>
        </craft-nav-item>
      </craft-nav-list>
    `;
    surface.append(chevronStyle);
    document.body.append(surface);
    const items = [...surface.querySelectorAll<CraftNavItem>('craft-nav-item')];
    await Promise.all(items.map((item) => item.updateComplete));

    const [users, , settings] = items as [
      CraftNavItem,
      CraftNavItem,
      CraftNavItem,
    ];
    const chevron = (item: CraftNavItem, toggle: string) =>
      getComputedStyle(item.shadowRoot!.querySelector(`${toggle} craft-icon`)!)
        .color;
    const label = (item: CraftNavItem) =>
      getComputedStyle(item.shadowRoot!.querySelector('.nav-item')!).color;

    return {
      background: getComputedStyle(surface).backgroundColor,
      rows: [
        {item: users, chevron: () => chevron(users, '.subnav-toggle')},
        {item: settings, chevron: () => chevron(settings, '.flyout-toggle')},
      ],
      label,
    };
  }

  it('draws a row’s chevrons quieter than its label, and still at 3:1', async () => {
    const {background, rows, label} = await sidebar();

    for (const {item, chevron} of rows) {
      const labelContrast = contrast(label(item), background);
      const chevronContrast = contrast(chevron(), background);

      expect(chevronContrast).toBeLessThan(labelContrast);
      expect(chevronContrast).toBeGreaterThanOrEqual(3);
    }
  });
});
