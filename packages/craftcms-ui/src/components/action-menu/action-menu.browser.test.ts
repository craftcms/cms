import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import {contrast} from '../../../test/contrast';
import type CraftButton from '../button/button.js';
import type CraftActionItem from '../action-item/action-item.js';
import type CraftActionMenu from './action-menu.js';
import './action-menu.js';
import '../action-item/action-item.js';
import '../button/button.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

async function renderMenu(markup: string): Promise<CraftActionMenu> {
  document.body.innerHTML = markup;
  const menu = document.querySelector<CraftActionMenu>('craft-action-menu')!;
  await menu.updateComplete;
  return menu;
}

function focusedText(): string | null | undefined {
  return (document.activeElement as HTMLElement | null)?.textContent;
}

it('tells assistive tech the button expands, not that it opens a menu', async () => {
  await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  const invoker = page.getByRole('button', {name: 'Open', expanded: false});

  await expect.element(invoker).toBeInTheDocument();
  await expect.element(invoker).not.toHaveAttribute('aria-haspopup');
});

it('keeps native roles on its items, with no menu around them', async () => {
  await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>Duplicate</craft-action-item>
        <craft-action-item href="#settings">Settings</craft-action-item>
      </div>
    </craft-action-menu>
  `);

  await userEvent.click(page.getByRole('button', {name: 'Open'}));

  await expect
    .element(page.getByRole('button', {name: 'Duplicate'}))
    .toBeVisible();
  await expect
    .element(page.getByRole('link', {name: 'Settings'}))
    .toBeVisible();
  await expect.element(page.getByRole('menu')).not.toBeInTheDocument();
  await expect.element(page.getByRole('menuitem')).not.toBeInTheDocument();
});

it('points the invoker at the content it controls', async () => {
  const menu = await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>Duplicate</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  const controls = menu
    .querySelector('[slot="invoker"]')!
    .getAttribute('aria-controls');

  expect(document.getElementById(controls!)).toBe(
    menu.querySelector('[slot="content"]')
  );
});

it.each([
  [undefined, 'Actions'],
  ['Entry actions', 'Entry actions'],
])('names its generated invoker from label %s', async (label, expected) => {
  const menu = document.createElement('craft-action-menu') as CraftActionMenu;
  if (label) {
    menu.label = label;
  }
  menu.actions = [{label: 'Duplicate'}];
  document.body.append(menu);
  await menu.updateComplete;

  await expect
    .element(page.getByRole('button', {name: expected, exact: true}))
    .toBeInTheDocument();
});

describe('when disabled', () => {
  it('marks a slotted invoker disabled and stays closed', async () => {
    const menu = await renderMenu(`
      <craft-action-menu disabled>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <craft-action-item>Duplicate</craft-action-item>
        </div>
      </craft-action-menu>
    `);
    const invoker = page.getByRole('button', {name: 'Open'});

    await expect.element(invoker).toHaveAttribute('aria-disabled', 'true');

    await userEvent.click(invoker, {force: true});
    menu.querySelector<HTMLElement>('[slot="invoker"]')!.focus();
    await userEvent.keyboard('{Enter}');
    await userEvent.keyboard(' ');
    await menu.updateComplete;

    expect(menu.open).toBe(false);
  });

  it('disables a generated invoker', async () => {
    const menu = document.createElement('craft-action-menu') as CraftActionMenu;
    menu.disabled = true;
    menu.actions = [{label: 'Duplicate'}];
    document.body.append(menu);
    await menu.updateComplete;

    await expect
      .element(page.getByRole('button', {name: 'Actions'}))
      .toBeDisabled();
  });
});

it('stays closed when an item is chosen while it is still opening', async () => {
  const menu = await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  const invoker = menu.querySelector<CraftButton>('craft-button')!;
  const item = menu.querySelector<HTMLElement>('craft-action-item')!;
  await invoker.updateComplete;

  invoker.click();
  item.click();
  await menu.updateComplete;

  expect(menu.open).toBe(false);
  expect(item.checkVisibility()).toBe(false);
});

it('closes on Escape from an item and returns focus to the invoker', async () => {
  const menu = await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>Duplicate</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  const invoker = menu.querySelector<CraftButton>('craft-button')!;

  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  await expect.poll(focusedText).toBe('Duplicate');
  await userEvent.keyboard('{Escape}');

  await expect.poll(() => menu.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('follows a link item on Space', async () => {
  await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item href="#space-target">Settings</craft-action-item>
      </div>
    </craft-action-menu>
  `);

  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  await expect.poll(focusedText).toBe('Settings');
  await userEvent.keyboard(' ');

  await expect.poll(() => location.hash).toBe('#space-target');
  history.replaceState(null, '', location.pathname + location.search);
});

it.each([
  ['Enter', () => userEvent.keyboard('{Enter}')],
  ['Space', () => userEvent.keyboard(' ')],
  ['a click', () => userEvent.click(page.getByRole('button', {name: 'Open'}))],
])(
  'moves focus to the first item it can reach when opened with %s',
  async (_how, open) => {
    const menu = await renderMenu(`
      <craft-action-menu>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <craft-action-item hidden>One</craft-action-item>
          <craft-action-item disabled>Two</craft-action-item>
          <craft-action-item>Three</craft-action-item>
        </div>
      </craft-action-menu>
    `);
    const invoker = menu.querySelector<CraftButton>('craft-button')!;
    await invoker.updateComplete;
    invoker.focus();

    await open();

    // Hidden items are skipped; disabled ones stay reachable, as with the arrow keys.
    await expect.poll(focusedText).toBe('Two');
  }
);

it('renders its items when it opens before the browser has been idle', async () => {
  // Items in a closed menu wait for the browser to be idle before rendering.
  vi.stubGlobal('requestIdleCallback', () => 0);
  vi.stubGlobal('cancelIdleCallback', () => {});

  try {
    const menu = await renderMenu(`
      <craft-action-menu>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <craft-action-item>Duplicate</craft-action-item>
          <craft-action-item href="#settings">Settings</craft-action-item>
        </div>
      </craft-action-menu>
    `);
    const invoker = menu.querySelector<CraftButton>('craft-button')!;
    await invoker.updateComplete;
    invoker.focus();

    await userEvent.keyboard('{Enter}');

    await expect.poll(focusedText).toBe('Duplicate');
    await expect
      .element(page.getByRole('link', {name: 'Settings'}))
      .toBeVisible();
  } finally {
    vi.unstubAllGlobals();
  }
});

describe('before the browser has been idle', () => {
  beforeEach(() => {
    vi.stubGlobal('requestIdleCallback', () => 0);
    vi.stubGlobal('cancelIdleCallback', () => {});
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('opens from an action item invoker', async () => {
    await renderMenu(`
      <craft-action-menu>
        <craft-action-item slot="invoker">Open</craft-action-item>
        <div slot="content">
          <craft-action-item>Duplicate</craft-action-item>
        </div>
      </craft-action-menu>
    `);

    await userEvent.click(page.getByRole('button', {name: 'Open'}));

    await expect
      .element(page.getByRole('button', {name: 'Duplicate'}))
      .toBeVisible();
  });

  it('renders the items in its body and footer when it opens', async () => {
    await renderMenu(`
      <craft-action-menu>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content-body">
          <craft-action-item>In the body</craft-action-item>
        </div>
        <craft-action-item slot="content-footer">In the footer</craft-action-item>
      </craft-action-menu>
    `);

    await userEvent.click(page.getByRole('button', {name: 'Open'}));

    await expect
      .element(page.getByRole('button', {name: 'In the body'}))
      .toBeVisible();
    await expect
      .element(page.getByRole('button', {name: 'In the footer'}))
      .toBeVisible();
  });
});

it('renders only the items still in the page, at idle unless they show', async () => {
  const idleCallbacks = new Map<number, IdleRequestCallback>();
  let nextHandle = 1;
  vi.stubGlobal('requestIdleCallback', (callback: IdleRequestCallback) => {
    idleCallbacks.set(nextHandle, callback);
    return nextHandle++;
  });
  vi.stubGlobal('cancelIdleCallback', (handle: number) =>
    idleCallbacks.delete(handle)
  );
  const runIdleCallbacks = () => {
    const callbacks = [...idleCallbacks.values()];
    idleCallbacks.clear();
    callbacks.forEach((callback) =>
      callback({didTimeout: false, timeRemaining: () => 50})
    );
  };

  try {
    const menu = await renderMenu(`
      <craft-action-menu>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <craft-action-item>Kept</craft-action-item>
          <craft-action-item>Removed</craft-action-item>
        </div>
      </craft-action-menu>
    `);
    const [kept, removed] =
      menu.querySelectorAll<CraftActionItem>('craft-action-item');
    await Promise.resolve();

    removed!.remove();
    runIdleCallbacks();

    await kept!.updateComplete;
    expect(kept!.hasUpdated).toBe(true);
    expect(removed!.hasUpdated).toBe(false);

    menu.querySelector('[slot="content"]')!.append(removed!);
    runIdleCallbacks();

    await removed!.updateComplete;
    expect(removed!.hasUpdated).toBe(true);

    // One moved out of the menu shows, so it renders without waiting for idle.
    const moved = document.createElement('craft-action-item');
    moved.textContent = 'Moved';
    menu.querySelector('[slot="content"]')!.append(moved);
    await Promise.resolve();
    document.body.append(moved);

    await expect
      .element(page.getByRole('button', {name: 'Moved'}))
      .toBeVisible();
  } finally {
    vi.unstubAllGlobals();
  }
});

it('moves focus to the search field when a searchable menu opens', async () => {
  await renderMenu(`
    <craft-action-menu searchable>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
      </div>
    </craft-action-menu>
  `);

  await userEvent.click(page.getByRole('button', {name: 'Open'}));

  await expect
    .element(page.getByRole('textbox', {name: 'Search'}))
    .toHaveFocus();
});

it('closes when Tab moves focus past its last item', async () => {
  const menu = await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>Duplicate</craft-action-item>
      </div>
    </craft-action-menu>
    <button type="button">Next</button>
  `);

  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  await expect.poll(focusedText).toBe('Duplicate');
  await userEvent.keyboard('{Tab}');

  await expect.poll(() => menu.open).toBe(false);
  await expect.element(page.getByRole('button', {name: 'Next'})).toHaveFocus();
});

it('keeps the search icon as the visible label while text is entered', async () => {
  const menu = await renderMenu(`
    <craft-action-menu searchable>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
      </div>
    </craft-action-menu>
  `);

  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  const search = page.getByRole('textbox', {name: 'Search'});
  await expect.element(search).toHaveFocus();
  await userEvent.keyboard('Fi');

  await expect.element(search).toHaveValue('Fi');
  await expect
    .element(
      menu.querySelector<HTMLElement>(
        'craft-input-search > craft-icon[slot="prefix"][name="search"]'
      )!
    )
    .toBeVisible();
});

it('keeps items within the popover when their content is wide', async () => {
  await import('../../styles/cp.css');
  const menu = await renderMenu(`
    <craft-action-menu>
      <button slot="invoker" type="button">Open</button>
      <div slot="content">
        <craft-action-item>${'Unbreakable '.repeat(40)}</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  menu.open = true;
  await menu.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(resolve));

  const item = menu.querySelector('craft-action-item')!;
  const content = item.parentElement!;
  const button = item.shadowRoot!.querySelector('.action-item')!;

  expect(content.getBoundingClientRect().width).toBeGreaterThan(0);
  expect(button.getBoundingClientRect().right).toBeLessThanOrEqual(
    content.getBoundingClientRect().right
  );
  expect(content.scrollWidth).toBe(content.clientWidth);
});

it('closes and returns focus to a craft-button invoker when an item is chosen with Enter', async () => {
  const menu = await renderMenu(`
    <craft-action-menu>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
      </div>
    </craft-action-menu>
  `);
  const invoker = menu.querySelector<CraftButton>('craft-button')!;
  await invoker.updateComplete;
  invoker.focus();
  await userEvent.keyboard('{Enter}');
  await menu.updateComplete;

  menu.querySelector<HTMLElement>('craft-action-item')!.focus();
  await userEvent.keyboard('{Enter}');
  await menu.updateComplete;

  expect(menu.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('spaces separators in slotted content, including ones added later, as it does those it renders from actions', async () => {
  await import('../../styles/cp.css');
  document.body.innerHTML = `
    <craft-action-menu id="slotted">
      <button slot="invoker" type="button">Open</button>
      <div slot="content">
        <craft-action-item>First</craft-action-item>
        <hr />
        <craft-action-item>Second</craft-action-item>
      </div>
    </craft-action-menu>
    <craft-action-menu id="generated"></craft-action-menu>
  `;
  const slotted = document.querySelector<CraftActionMenu>('#slotted')!;
  const generated = document.querySelector<CraftActionMenu>('#generated')!;
  generated.actions = [
    {type: 'button', label: 'First'},
    {type: 'hr'},
    {type: 'button', label: 'Second'},
  ];
  await slotted.updateComplete;
  await generated.updateComplete;
  slotted.open = true;
  generated.open = true;
  await slotted.updateComplete;
  await generated.updateComplete;

  const later = document.createElement('hr');
  slotted.querySelector('[slot="content"]')!.append(later);
  await new Promise((resolve) => requestAnimationFrame(resolve));

  const spacing = (hr: Element) => {
    const style = getComputedStyle(hr);

    return [style.marginBlockStart, style.marginBlockEnd, style.marginInline];
  };
  const expected = spacing(generated.querySelector('hr')!);

  expect(expected[0]).not.toBe('0px');
  expect(spacing(slotted.querySelector('hr')!)).toEqual(expected);
  expect(spacing(later)).toEqual(expected);
});

it('leaves a flush craft-button invoker pulled in on both sides, outside a button group', async () => {
  document.body.innerHTML = `
    <craft-action-menu>
      <craft-button slot="invoker" variant="plain" size="small" icon="ellipsis" flush aria-label="Actions"></craft-button>
    </craft-action-menu>
  `;
  const invoker = document.querySelector<CraftButton>('craft-button')!;
  await invoker.updateComplete;
  const style = getComputedStyle(invoker);

  expect(parseFloat(style.marginInlineEnd)).toBeLessThan(0);
  expect(style.marginInlineStart).toBe(style.marginInlineEnd);
});

it.each(['light', 'dark'])(
  'sets the search placeholder at 4.5:1 against the menu inside a shadow root in the %s theme',
  async (theme) => {
    await import('../../styles/cp.css');
    document.body.innerHTML = `<div data-theme="${theme}"><div></div></div>`;
    const shadowRoot = document
      .querySelector('[data-theme] > div')!
      .attachShadow({mode: 'open'});
    shadowRoot.innerHTML = `
      <craft-action-menu searchable>
        <button slot="invoker" type="button">Open</button>
        <div slot="content">
          <craft-action-item>First</craft-action-item>
        </div>
      </craft-action-menu>
    `;
    const menu =
      shadowRoot.querySelector<CraftActionMenu>('craft-action-menu')!;
    await menu.updateComplete;
    menu.open = true;
    await menu.updateComplete;

    const input = menu.querySelector<HTMLInputElement>(
      '.action-menu__search input'
    )!;
    const placeholder = getComputedStyle(input, '::placeholder');
    const surface = getComputedStyle(
      document.querySelector('[data-theme]')!
    ).getPropertyValue('--c-surface-overlay');

    expect(placeholder.opacity).toBe('1');
    expect(contrast(placeholder.color, surface)).toBeGreaterThanOrEqual(4.5);
  }
);

it('moves focus to the first item when it opens with items from a provider', async () => {
  const menu = document.createElement('craft-action-menu') as CraftActionMenu;
  menu.actions = () => [{label: 'Duplicate'}, {label: 'Delete'}];
  document.body.append(menu);
  await menu.updateComplete;

  await userEvent.click(page.getByRole('button', {name: 'Actions'}));

  await expect.poll(focusedText).toBe('Duplicate');
});

it.each([
  [
    'is opened before its first update',
    async () => {
      await renderMenu(`
        <craft-action-menu searchable open>
          <craft-button slot="invoker" type="button">Open</craft-button>
          <div slot="content">
            <craft-action-item>First</craft-action-item>
          </div>
        </craft-action-menu>
      `);
    },
  ],
  [
    'is made searchable as it opens',
    async () => {
      const menu = await renderMenu(`
        <craft-action-menu>
          <craft-button slot="invoker" type="button">Open</craft-button>
          <div slot="content">
            <craft-action-item>First</craft-action-item>
          </div>
        </craft-action-menu>
      `);
      menu.searchable = true;
      menu.open = true;
      await menu.updateComplete;
    },
  ],
])(
  'moves focus to the search field when a slotted menu %s',
  async (_, open) => {
    await open();

    await expect
      .element(page.getByRole('textbox', {name: 'Search'}))
      .toHaveFocus();
  }
);

describe('submenus', () => {
  const markup = (attributes = '') => `
    <craft-action-menu ${attributes}>
      <craft-button slot="invoker" type="button">Add</craft-button>
      <div slot="content">
        <craft-action-item>Text</craft-action-item>
        <craft-action-menu submenu>
          <craft-action-item slot="invoker">Media</craft-action-item>
          <div slot="content">
            <craft-action-item>Image</craft-action-item>
            <craft-action-item>Video</craft-action-item>
          </div>
        </craft-action-menu>
        <craft-action-item>Quote</craft-action-item>
      </div>
    </craft-action-menu>
  `;

  async function openOnMedia(attributes = '') {
    const menu = await renderMenu(markup(attributes));
    const submenu = menu.querySelector<CraftActionMenu>('[submenu]')!;
    await userEvent.click(page.getByRole('button', {name: 'Add'}));
    await expect.poll(focusedText).toBe('Text');
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Media');

    return {menu, submenu};
  }

  afterEach(() => {
    document.documentElement.removeAttribute('dir');
  });

  it('tells assistive tech the item expands, and whether it has', async () => {
    const {submenu} = await openOnMedia();
    const item = page.getByRole('button', {name: 'Media'});

    await expect.element(item).toHaveAttribute('aria-expanded', 'false');
    await expect.element(item).not.toHaveAttribute('aria-haspopup');

    await userEvent.keyboard('{ArrowRight}');

    await expect.poll(() => submenu.open).toBe(true);
    await expect.element(item).toHaveAttribute('aria-expanded', 'true');
  });

  it.each([['{ArrowRight}'], ['{Enter}'], [' ']])(
    'opens on %s with focus on its first item, and arrows stay inside it',
    async (key) => {
      const {menu} = await openOnMedia();

      await userEvent.keyboard(key);
      await expect.poll(focusedText).toBe('Image');

      await userEvent.keyboard('{ArrowDown}');
      await expect.poll(focusedText).toBe('Video');
      // Wraps within the submenu, rather than reaching Quote or Text.
      await userEvent.keyboard('{ArrowDown}');
      await expect.poll(focusedText).toBe('Image');
      expect(menu.open).toBe(true);
    }
  );

  it.each([['{ArrowLeft}'], ['{Escape}']])(
    'closes on %s and returns focus to its item, leaving the menu open',
    async (key) => {
      const {menu, submenu} = await openOnMedia();
      await userEvent.keyboard('{ArrowRight}');
      await expect.poll(focusedText).toBe('Image');

      await userEvent.keyboard(key);

      await expect.poll(() => submenu.open).toBe(false);
      await expect.poll(focusedText).toBe('Media');
      expect(menu.open).toBe(true);

      // The menu's own arrow keys work again from there.
      await userEvent.keyboard('{ArrowDown}');
      await expect.poll(focusedText).toBe('Quote');
    }
  );

  it('opens toward the start of the line in RTL', async () => {
    document.documentElement.setAttribute('dir', 'rtl');
    const {submenu} = await openOnMedia();

    await userEvent.keyboard('{ArrowRight}');
    await menuUpdate(submenu);
    expect(submenu.open).toBe(false);

    await userEvent.keyboard('{ArrowLeft}');
    await expect.poll(focusedText).toBe('Image');
    await userEvent.keyboard('{ArrowRight}');
    await expect.poll(focusedText).toBe('Media');
  });

  it.each([['ltr'], ['rtl']])(
    'overlaps its menu in %s, with its first item level with its own',
    async (dir) => {
      document.documentElement.setAttribute('dir', dir);
      const {menu, submenu} = await openOnMedia();
      await userEvent.keyboard(dir === 'rtl' ? '{ArrowLeft}' : '{ArrowRight}');
      await expect.poll(focusedText).toBe('Image');
      await menuUpdate(submenu);

      const control = (item: Element) =>
        item
          .shadowRoot!.querySelector('[part="control"]')!
          .getBoundingClientRect();
      const paneOf = (target: CraftActionMenu) =>
        target
          .shadowRoot!.querySelector('.popover-pane')!
          .getBoundingClientRect();
      const [media, image] = submenu.querySelectorAll('craft-action-item');
      const outer = paneOf(menu);
      const inner = paneOf(submenu);

      expect(control(image!).top).toBeCloseTo(control(media!).top, 0);
      // Over the menu's edge, but not over the item's label.
      const overlap =
        dir === 'rtl' ? inner.right - outer.left : outer.right - inner.left;
      expect(overlap).toBeGreaterThan(2);
      expect(overlap).toBeLessThan(outer.width / 4);
    }
  );

  it('opens below its item when there is no room beside it', async () => {
    await page.viewport(320, 600);

    try {
      const {submenu} = await openOnMedia();
      await userEvent.keyboard('{ArrowRight}');
      await expect.poll(focusedText).toBe('Image');

      const pane = submenu
        .shadowRoot!.querySelector('.popover-pane')!
        .getBoundingClientRect();
      const item = submenu
        .querySelector('craft-action-item')!
        .shadowRoot!.querySelector('[part="control"]')!
        .getBoundingClientRect();

      expect(pane.left).toBeGreaterThanOrEqual(0);
      expect(pane.right).toBeLessThanOrEqual(320);
      expect(pane.top).toBeGreaterThanOrEqual(item.bottom);
    } finally {
      await page.viewport(1280, 720);
    }
  });

  it('closes every menu when one of its items is chosen, and reports it once', async () => {
    const {menu, submenu} = await openOnMedia();
    const button = menu.querySelector<CraftButton>('craft-button')!;
    const selected: string[] = [];
    document.addEventListener('craft-select', (event) =>
      selected.push(
        ((event as CustomEvent).detail.item as HTMLElement).textContent!
      )
    );
    await userEvent.keyboard('{ArrowRight}');
    await expect.poll(focusedText).toBe('Image');

    await userEvent.keyboard('{Enter}');

    await expect.poll(() => menu.open).toBe(false);
    expect(submenu.open).toBe(false);
    await expect.poll(() => document.activeElement).toBe(button);
    expect(selected).toEqual(['Image']);
  });

  it('closes every menu on a click outside them', async () => {
    const {menu, submenu} = await openOnMedia();
    const outside = document.createElement('p');
    outside.textContent = 'Outside';
    outside.style.marginBlockStart = '400px';
    document.body.append(outside);
    await userEvent.keyboard('{ArrowRight}');
    await expect.poll(() => submenu.open).toBe(true);

    await userEvent.click(outside);

    await expect.poll(() => menu.open).toBe(false);
    expect(submenu.open).toBe(false);
  });

  it('opens on hover without taking focus', async () => {
    const {submenuHoverIntent} =
      await import('../../utilities/hover-intent.js');
    const options = submenuHoverIntent.options;
    submenuHoverIntent.options = {
      warmUpDelay: 0,
      closeDelay: 0,
      coolDownDelay: 0,
      graceDelay: 0,
    };

    try {
      const {submenu} = await openOnMedia();

      await userEvent.hover(page.getByRole('button', {name: 'Media'}));

      await expect.poll(() => submenu.open).toBe(true);
      expect(focusedText()).toBe('Media');

      // Moving into the submenu keeps it open.
      await userEvent.hover(page.getByRole('button', {name: 'Video'}));
      await new Promise((resolve) => setTimeout(resolve, 50));
      expect(submenu.open).toBe(true);

      await userEvent.hover(page.getByRole('button', {name: 'Quote'}));
      await expect.poll(() => submenu.open).toBe(false);
    } finally {
      submenuHoverIntent.options = options;
      submenuHoverIntent.reset();
    }
  });

  it('shows its items in the menu while the menu is searched', async () => {
    const menu = await renderMenu(markup('searchable'));
    await userEvent.click(page.getByRole('button', {name: 'Add'}));
    const search = page.getByRole('textbox', {name: 'Search'});
    await expect.element(search).toHaveFocus();

    await userEvent.keyboard('vid');

    await expect
      .element(page.getByRole('button', {name: 'Video'}))
      .toBeVisible();
    // The items' hosts have no box, so their buttons are what show.
    const shows = (label: string) =>
      [...menu.querySelectorAll('craft-action-item')]
        .find((item) => item.textContent === label)!
        .shadowRoot!.querySelector('[part="control"]')!
        .checkVisibility();
    expect(shows('Video')).toBe(true);
    expect(shows('Media')).toBe(false);
    expect(shows('Text')).toBe(false);
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Video');
    await userEvent.keyboard('{ArrowDown}');
    // The only match, so it wraps to itself.
    await expect.poll(focusedText).toBe('Video');

    // Searching for the submenu's name finds everything in it.
    await userEvent.keyboard(
      '{Backspace}{Backspace}{Backspace}{Backspace}medi'
    );
    await expect.element(search).toHaveFocus();
    await expect
      .element(page.getByRole('button', {name: 'Image'}))
      .toBeVisible();
    await expect
      .element(page.getByRole('button', {name: 'Video'}))
      .toBeVisible();

    await userEvent.keyboard('{ArrowDown}{Enter}');
    await expect.poll(() => menu.open).toBe(false);
  });

  /** Whether `label`'s item shows: hosts have no box, so their buttons show. */
  const shows = (menu: CraftActionMenu, label: string) =>
    [...menu.querySelectorAll('craft-action-item')]
      .find((item) => item.textContent === label)!
      .shadowRoot!.querySelector('[part="control"]')!
      .checkVisibility();

  async function openSearchable(attributes = 'searchable') {
    const menu = await renderMenu(markup(attributes));
    const submenu = menu.querySelector<CraftActionMenu>('[submenu]')!;
    await userEvent.click(page.getByRole('button', {name: 'Add'}));
    const search = page.getByRole('textbox', {name: 'Search'});
    await expect.element(search).toHaveFocus();

    return {menu, submenu, search};
  }

  it('opens on Space in a searchable menu, rather than searching for a space', async () => {
    const {submenu, search} = await openSearchable();
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Text');
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Media');

    await userEvent.keyboard(' ');

    await expect.poll(() => submenu.open).toBe(true);
    await expect.poll(focusedText).toBe('Image');
    await expect.element(search).toHaveValue('');
  });

  it('keeps filtering a submenu a hover opened before the search began', async () => {
    const {submenuHoverIntent} =
      await import('../../utilities/hover-intent.js');
    const options = submenuHoverIntent.options;
    submenuHoverIntent.options = {
      warmUpDelay: 0,
      closeDelay: 0,
      coolDownDelay: 0,
      graceDelay: 0,
    };

    try {
      const {menu, submenu, search} = await openSearchable();
      await userEvent.hover(page.getByRole('button', {name: 'Media'}));
      await expect.poll(() => submenu.open).toBe(true);
      await expect.element(search).toHaveFocus();

      // One keystroke: each later one would filter again after the submenu
      // closes.
      await userEvent.keyboard('v');
      await menuUpdate(submenu);

      expect(submenu.open).toBe(false);
      expect(shows(menu, 'Video')).toBe(true);
      expect(shows(menu, 'Image')).toBe(false);
    } finally {
      submenuHoverIntent.options = options;
      submenuHoverIntent.reset();
    }
  });

  it('shows all of a submenu’s items again once the search is cleared', async () => {
    const {menu, submenu} = await openSearchable();
    await userEvent.keyboard('vid');
    await expect.poll(() => shows(menu, 'Image')).toBe(false);

    await userEvent.keyboard('{Backspace}{Backspace}{Backspace}');
    submenu.open = true;
    await menuUpdate(submenu);

    expect(shows(menu, 'Image')).toBe(true);
    expect(shows(menu, 'Video')).toBe(true);
  });

  it('leaves a disabled submenu’s items out of a search', async () => {
    const menu = await renderMenu(markup('searchable'));
    menu.querySelector<CraftActionMenu>('[submenu]')!.disabled = true;
    await userEvent.click(page.getByRole('button', {name: 'Add'}));
    await expect
      .element(page.getByRole('textbox', {name: 'Search'}))
      .toHaveFocus();

    await userEvent.keyboard('ima');
    await menuUpdate(menu);

    expect(shows(menu, 'Image')).toBe(false);
  });

  it('can be enabled after it renders disabled', async () => {
    const menu = await renderMenu(markup());
    const submenu = menu.querySelector<CraftActionMenu>('[submenu]')!;
    const item = submenu.querySelector<CraftActionItem>('[slot="invoker"]')!;
    submenu.disabled = true;
    await menuUpdate(submenu);
    expect(item.disabled).toBe(true);

    submenu.disabled = false;
    await menuUpdate(submenu);

    expect(item.disabled).toBe(false);
  });

  it('reports a choice once from a data-driven submenu in a searched slotted menu', async () => {
    const menu = await renderMenu(`
      <craft-action-menu searchable>
        <craft-button slot="invoker" type="button">Add</craft-button>
        <div slot="content">
          <craft-action-item>Text</craft-action-item>
        </div>
      </craft-action-menu>
    `);
    const submenu = document.createElement('craft-action-menu');
    submenu.submenu = true;
    const invoker = document.createElement('craft-action-item');
    invoker.slot = 'invoker';
    invoker.textContent = 'Media';
    submenu.append(invoker);
    submenu.actions = [{label: 'Image'}];
    menu.querySelector('[slot="content"]')!.append(submenu);
    const selected = vi.fn();
    document.addEventListener('craft-select', selected);

    try {
      await userEvent.click(page.getByRole('button', {name: 'Add'}));
      await userEvent.keyboard('ima');
      await userEvent.click(page.getByRole('button', {name: 'Image'}));

      await expect.poll(() => menu.open).toBe(false);
      expect(selected).toHaveBeenCalledOnce();
    } finally {
      document.removeEventListener('craft-select', selected);
    }
  });

  it('builds submenus from data-driven items', async () => {
    const menu = document.createElement('craft-action-menu') as CraftActionMenu;
    const onClick = vi.fn();
    menu.actions = [
      {label: 'Text'},
      {
        type: 'submenu',
        label: 'Media',
        icon: 'image',
        items: [{label: 'Image', onClick}, {label: 'Video'}],
      },
      {type: 'submenu', label: 'Hidden', hidden: true, items: [{label: 'X'}]},
    ];
    const selected = vi.fn();
    menu.addEventListener('craft-select', selected);
    document.body.append(menu);
    await menu.updateComplete;

    await userEvent.click(page.getByRole('button', {name: 'Actions'}));
    await expect.poll(focusedText).toBe('Text');
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Media');
    // The hidden submenu's item is skipped.
    await userEvent.keyboard('{ArrowDown}');
    await expect.poll(focusedText).toBe('Text');
    await userEvent.keyboard('{ArrowUp}{ArrowRight}');
    await expect.poll(focusedText).toBe('Image');
    await userEvent.keyboard('{Enter}');

    await expect.poll(() => menu.open).toBe(false);
    expect(onClick).toHaveBeenCalledOnce();
    expect(selected).toHaveBeenCalledOnce();
    expect(selected.mock.calls[0]![0].detail.item.label).toBe('Image');
  });
});

async function menuUpdate(menu: CraftActionMenu): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 50));
  await menu.updateComplete;
}
