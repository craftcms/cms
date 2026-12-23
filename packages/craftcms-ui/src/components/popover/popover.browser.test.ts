import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import type CraftButton from '../button/button.js';
import type CraftSelectRich from '../select-rich/select-rich.js';
import type CraftPopover from './popover.js';
import '../button/button.js';
import '../select-rich/select-rich.js';
import './popover.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

afterEach(() => {
  document.body.innerHTML = '';
  vi.useRealTimers();
});

it('opens toward the start of the line in right-to-left layouts', async () => {
  document.body.innerHTML = `
    <div dir="rtl" style="position: fixed; top: 100px; left: 200px;">
      <craft-popover placement="bottom-start" open>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content" style="width: 100px; height: 40px;">Menu</div>
      </craft-popover>
    </div>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(resolve));
  await new Promise((resolve) => requestAnimationFrame(resolve));
  const invoker = document
    .querySelector('craft-button')!
    .getBoundingClientRect();
  const popup = popover
    .shadowRoot!.querySelector('[part~="popup"]')!
    .getBoundingClientRect();

  expect(popup.right).toBeCloseTo(invoker.right, 0);
  expect(popup.left).toBeLessThan(invoker.left);
});

it('hides its invoker along with itself when hidden', async () => {
  document.body.innerHTML = `
    <craft-popover hidden>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">Menu</div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;
  const invoker = document.querySelector('craft-button')!;

  expect(invoker.getBoundingClientRect().width).toBe(0);

  popover.hidden = false;

  expect(invoker.getBoundingClientRect().width).toBeGreaterThan(0);
});

it('gives the panel itself no role', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content"><button type="button">Pick</button></div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;

  await expect
    .element(page.getByRole('button', {name: 'Open', expanded: false}))
    .toBeInTheDocument();

  await userEvent.click(page.getByRole('button', {name: 'Open'}));

  await expect
    .element(page.getByRole('button', {name: 'Open', expanded: true}))
    .toBeInTheDocument();
  await expect.element(page.getByRole('button', {name: 'Pick'})).toBeVisible();
  await expect.element(page.getByRole('dialog')).not.toBeInTheDocument();
});

describe('when focus moves', () => {
  async function openWith(markup: string): Promise<CraftPopover> {
    document.body.innerHTML = markup;
    const popover = document.querySelector<CraftPopover>('craft-popover')!;
    await popover.updateComplete;
    popover.open = true;
    await popover.updateComplete;
    return popover;
  }

  it('stays open while focus moves within it', async () => {
    const popover = await openWith(`
      <craft-popover>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <button type="button">One</button>
          <button type="button">Two</button>
        </div>
      </craft-popover>
    `);

    page.getByRole('button', {name: 'One'}).element().focus();
    await userEvent.keyboard('{Tab}');
    await userEvent.keyboard('{Shift>}{Tab}{Tab}{/Shift}');
    await popover.updateComplete;

    expect(document.activeElement).toBe(
      popover.querySelector('[slot="invoker"]')
    );
    expect(popover.open).toBe(true);
  });

  it('closes once focus leaves, leaving focus on the next control', async () => {
    const popover = await openWith(`
      <craft-popover>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content"><button type="button">Pick</button></div>
      </craft-popover>
      <button type="button">Next</button>
    `);

    page.getByRole('button', {name: 'Pick'}).element().focus();
    await userEvent.keyboard('{Tab}');

    await expect.poll(() => popover.open).toBe(false);
    await expect
      .element(page.getByRole('button', {name: 'Next'}))
      .toHaveFocus();
  });

  it('stays open when focus moves to an invoker linked with for', async () => {
    const popover = await openWith(`
      <button type="button" id="trigger">Open</button>
      <craft-popover for="trigger">
        <div slot="content"><button type="button">Pick</button></div>
      </craft-popover>
    `);

    page.getByRole('button', {name: 'Pick'}).element().focus();
    document.getElementById('trigger')!.focus();
    await popover.updateComplete;

    expect(popover.open).toBe(true);
  });

  it('stays open when focus moves to another button that controls its content', async () => {
    const popover = await openWith(`
      <a href="#" id="anchor">Settings</a>
      <button type="button" aria-controls="subnav">Show submenu</button>
      <craft-popover for="anchor">
        <div slot="content" id="subnav"><button type="button">Pick</button></div>
      </craft-popover>
    `);

    page.getByRole('button', {name: 'Pick'}).element().focus();
    page.getByRole('button', {name: 'Show submenu'}).element().focus();
    await popover.updateComplete;

    expect(popover.open).toBe(true);
  });

  it('stays open while focus is in a popover nested in its content', async () => {
    const outer = await openWith(`
      <craft-popover class="outer">
        <craft-button slot="invoker" type="button">Outer</craft-button>
        <div slot="content">
          <craft-popover class="inner">
            <craft-button slot="invoker" type="button">Inner</craft-button>
            <div slot="content"><button type="button">Deep</button></div>
          </craft-popover>
        </div>
      </craft-popover>
    `);
    const inner = outer.querySelector<CraftPopover>('.inner')!;
    await inner.updateComplete;
    inner.open = true;
    await inner.updateComplete;

    page.getByRole('button', {name: 'Inner'}).element().focus();
    page.getByRole('button', {name: 'Deep'}).element().focus();
    await outer.updateComplete;

    expect(outer.open).toBe(true);
    expect(inner.open).toBe(true);
  });

  it('stays open when text in the panel is clicked', async () => {
    const popover = await openWith(`
      <craft-popover>
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content">
          <p>Columns</p>
          <button type="button">Pick</button>
        </div>
      </craft-popover>
    `);

    page.getByRole('button', {name: 'Pick'}).element().focus();
    await userEvent.click(page.getByText('Columns'));
    await popover.updateComplete;

    expect(popover.open).toBe(true);
  });

  it('stays open, and checks a checkbox, when its label is clicked inside a focusable container', async () => {
    const popover = await openWith(`
      <main tabindex="-1">
        <craft-popover>
          <craft-button slot="invoker" type="button">Open</craft-button>
          <div slot="content-body">
            <h2 tabindex="-1">Columns</h2>
            <label><input type="checkbox" /> Include sensitive data</label>
          </div>
        </craft-popover>
      </main>
    `);

    page.getByRole('heading', {name: 'Columns'}).element().focus();
    await userEvent.click(page.getByText('Include sensitive data'));
    await popover.updateComplete;

    expect(popover.open).toBe(true);
    await expect
      .element(page.getByRole('checkbox', {name: 'Include sensitive data'}))
      .toBeChecked();
  });
});

it('leaves a click outside a select’s open list to close only the list', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  document.body.innerHTML = `
    <main tabindex="-1"><p>Outside</p></main>
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content">
        <craft-select-rich label="Status">
          <craft-option .value="all" selected>All</craft-option>
          <craft-option .value="live">Live</craft-option>
        </craft-select-rich>
      </div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const select = popover.querySelector<CraftSelectRich>('craft-select-rich')!;
  await popover.updateComplete;
  popover.open = true;
  await popover.updateComplete;
  page.getByRole('combobox', {name: 'Status'}).element().focus();
  select.open = true;
  await select.updateComplete;

  await userEvent.click(page.getByText('Outside'));
  await vi.runOnlyPendingTimersAsync();

  expect(select.open).toBe(false);
  expect(popover.open).toBe(true);

  await userEvent.click(page.getByText('Outside'));
  await vi.runOnlyPendingTimersAsync();

  expect(popover.open).toBe(false);
});

it('leaves a click outside a nested popover to close only the nested one', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  document.body.innerHTML = `
    <main tabindex="-1"><p>Outside</p></main>
    <craft-popover class="outer">
      <craft-button slot="invoker" type="button">Outer</craft-button>
      <div slot="content">
        <craft-popover class="inner">
          <craft-button slot="invoker" type="button">Inner</craft-button>
          <div slot="content"><button type="button">Deep</button></div>
        </craft-popover>
      </div>
    </craft-popover>
  `;
  const outer = document.querySelector<CraftPopover>('.outer')!;
  const inner = document.querySelector<CraftPopover>('.inner')!;
  await outer.updateComplete;
  await userEvent.click(page.getByRole('button', {name: 'Outer'}));
  await userEvent.click(page.getByRole('button', {name: 'Inner'}));
  await inner.updateComplete;
  expect(inner.open).toBe(true);

  await userEvent.click(page.getByText('Outside'));
  await vi.runOnlyPendingTimersAsync();

  expect(inner.open).toBe(false);
  expect(outer.open).toBe(true);

  await userEvent.click(page.getByText('Outside'));
  await vi.runOnlyPendingTimersAsync();

  expect(outer.open).toBe(false);
});

it('closes on a click outside whose pointerdown is canceled, as a drag handle’s is', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  document.body.innerHTML = `
    <p class="handle">Drag me</p>
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content"><button type="button">Pick</button></div>
    </craft-popover>
  `;
  document
    .querySelector('.handle')!
    .addEventListener('pointerdown', (event) => event.preventDefault());
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;
  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  await popover.updateComplete;
  expect(popover.open).toBe(true);

  await userEvent.click(page.getByText('Drag me'));
  await vi.runOnlyPendingTimersAsync();

  expect(popover.open).toBe(false);
});

it('returns focus to the invoker, and stays closed, when Enter inside it calls hide()', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content"><button type="button" class="pick">Pick</button></div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector<CraftButton>('craft-button')!;
  const pick = popover.querySelector<HTMLButtonElement>('.pick')!;
  pick.addEventListener('click', () => {
    void popover.hide();
  });
  await invoker.updateComplete;
  invoker.focus();
  await userEvent.keyboard('{Enter}');
  await popover.updateComplete;

  pick.focus();
  await userEvent.keyboard('{Enter}');
  await popover.updateComplete;

  expect(popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('returns focus to the invoker when Escape closes it from its slotted content', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content-body"><button type="button" class="pick">Pick</button></div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector<CraftButton>('craft-button')!;
  await invoker.updateComplete;
  popover.open = true;
  await popover.updateComplete;

  popover.querySelector<HTMLButtonElement>('.pick')!.focus();
  await userEvent.keyboard('{Escape}');
  await popover.updateComplete;

  expect(popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('closes and keeps focus on the invoker when Escape is pressed there', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content-body"><button type="button">Pick</button></div>
    </craft-popover>
  `;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector<CraftButton>('craft-button')!;
  await invoker.updateComplete;
  invoker.focus();
  await userEvent.keyboard('{Enter}');
  await popover.updateComplete;

  await userEvent.keyboard('{Escape}');
  await popover.updateComplete;

  expect(popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('lets one Escape close the popover around it after it was closed another way', async () => {
  document.body.innerHTML = `
    <craft-popover class="outer">
      <craft-button slot="invoker" type="button">Outer</craft-button>
      <div slot="content-body">
        <craft-popover class="inner">
          <craft-button slot="invoker" type="button">Inner</craft-button>
          <div slot="content-body"><button type="button">Pick</button></div>
        </craft-popover>
      </div>
    </craft-popover>
  `;
  const outer = document.querySelector<CraftPopover>('.outer')!;
  const inner = document.querySelector<CraftPopover>('.inner')!;
  const outerInvoker = outer.querySelector<CraftButton>('craft-button')!;
  const innerInvoker = inner.querySelector<CraftButton>('craft-button')!;
  await outerInvoker.updateComplete;
  outerInvoker.focus();
  await userEvent.keyboard('{Enter}');
  await outer.updateComplete;
  await inner.show();
  await inner.hide();

  innerInvoker.focus();
  await userEvent.keyboard('{Escape}');
  await outer.updateComplete;

  expect(outer.open).toBe(false);
  expect(document.activeElement).toBe(outerInvoker);
});

it('keeps Escape from reaching a container while it closes the popover', async () => {
  document.body.innerHTML = `
    <section>
      <craft-popover>
        <craft-button slot="invoker" type="button">Context</craft-button>
        <div slot="content"><label><input type="checkbox"> Title</label></div>
      </craft-popover>
    </section>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const escapes: boolean[] = [];
  document
    .querySelector('section')!
    .addEventListener('keydown', (event) =>
      escapes.push(event.defaultPrevented)
    );
  await popover.updateComplete;

  await userEvent.click(document.querySelector('craft-button')!);
  await expect.poll(() => popover.open).toBe(true);
  popover.querySelector('input')!.focus();
  await userEvent.keyboard('{Escape}');

  await expect.poll(() => popover.open).toBe(false);

  // Closed, the popover leaves Escape to the container.
  document.querySelector<HTMLElement>('craft-button')!.focus();
  await userEvent.keyboard('{Escape}');

  expect(escapes).toEqual([true, false]);
});

async function openTallPopover(
  wrapperStyle: string,
  popoverStyle = ''
): Promise<{pane: DOMRect; footer: DOMRect}> {
  document.body.innerHTML = `
    <div style="${wrapperStyle}">
      <craft-popover style="${popoverStyle}">
        <craft-button slot="invoker" type="button">View</craft-button>
        <div slot="content-body" style="block-size: 3000px">Columns</div>
        <div slot="content-footer"><button type="button">Close</button></div>
      </craft-popover>
    </div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;
  await popover.show();

  const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
  const footer = popover.querySelector('[slot="content-footer"]')!;
  await expect
    .poll(() => pane.getBoundingClientRect().height)
    .toBeGreaterThan(0);
  await new Promise((resolve) => requestAnimationFrame(resolve));

  return {
    pane: pane.getBoundingClientRect(),
    footer: footer.getBoundingClientRect(),
  };
}

it('grows to the room below its invoker, keeping its footer in view', async () => {
  const {pane, footer} = await openTallPopover('padding: 8px');

  expect(pane.height).toBeGreaterThan(window.innerHeight * 0.4);
  expect(pane.bottom).toBeCloseTo(window.innerHeight - 16, -1);
  expect(footer.bottom).toBeLessThanOrEqual(window.innerHeight);
});

it('grows to the room above its invoker when it opens upward', async () => {
  const {pane, footer} = await openTallPopover(
    'position: fixed; inset-block-end: 8px; inset-inline-start: 8px'
  );

  expect(pane.top).toBeCloseTo(16, -1);
  expect(pane.height).toBeGreaterThan(window.innerHeight * 0.4);
  expect(footer.bottom).toBeLessThanOrEqual(window.innerHeight);
});

it('flips to the side with more room when its content grows after it opens', async () => {
  document.body.innerHTML = `
    <div style="position: fixed; inset-block-end: 90px; inset-inline-start: 8px">
      <craft-popover>
        <craft-button slot="invoker" type="button">Add</craft-button>
        <div slot="content-body"></div>
      </craft-popover>
    </div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector('craft-button')!;
  const content = popover.querySelector<HTMLElement>('[slot="content-body"]')!;
  await popover.updateComplete;
  const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
  await popover.show();
  await expect
    .poll(() => pane.getBoundingClientRect().top)
    .toBeGreaterThanOrEqual(invoker.getBoundingClientRect().bottom);

  content.style.blockSize = '300px';

  await expect
    .poll(() => pane.getBoundingClientRect().bottom)
    .toBeLessThanOrEqual(invoker.getBoundingClientRect().top);
  expect(pane.scrollHeight).toBe(pane.clientHeight);
});

it('settles on its size when its content overflows a pane with no room on its side', async () => {
  document.body.innerHTML = `
    <div style="position: fixed; inset-block-start: 40px; inset-inline-start: 8px">
      <craft-popover placement="top-start">
        <craft-button slot="invoker" type="button">Open</craft-button>
        <div slot="content" style="position: relative; block-size: 0">
          <div style="position: absolute; inset-block-start: 0; block-size: 8px; inline-size: 40px"></div>
        </div>
      </craft-popover>
    </div>`;
  const setProperty = CSSStyleDeclaration.prototype.setProperty;
  let fits = 0;
  vi.spyOn(CSSStyleDeclaration.prototype, 'setProperty').mockImplementation(
    function (this: CSSStyleDeclaration, property: string, ...rest) {
      if (property === '--_popover-available-block-size' && ++fits > 50) {
        throw new Error('The popover kept refitting itself.');
      }

      return setProperty.call(this, property, ...rest);
    }
  );
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;

  await popover.show();
  await new Promise((resolve) => requestAnimationFrame(resolve));
  await new Promise((resolve) => requestAnimationFrame(resolve));

  expect(fits).toBeGreaterThan(0);
  expect(fits).toBeLessThan(10);
  vi.restoreAllMocks();
});

it('keeps to an explicit --popover-max-block-size', async () => {
  const {pane} = await openTallPopover(
    'padding: 8px',
    '--popover-max-block-size: 120px'
  );

  expect(pane.height).toBe(120);
});

function offsetFromInvoker(popover: CraftPopover, invoker: Element) {
  const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
  const paneRect = pane.getBoundingClientRect();
  const invokerRect = invoker.getBoundingClientRect();

  return {
    x: Math.round(paneRect.left - invokerRect.left),
    y: Math.round(paneRect.top - invokerRect.bottom),
  };
}

it('opens below its invoker inside a transformed, clipping ancestor', async () => {
  document.body.innerHTML = `
    <div style="overflow: hidden; height: 60px; transform: translateZ(0); container-type: inline-size; margin: 40px">
      <craft-popover distance="4">
        <button slot="invoker" type="button">Open</button>
        <div slot="content" style="height: 150px">Content</div>
      </craft-popover>
    </div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector('button')!;

  await popover.show();

  expect(offsetFromInvoker(popover, invoker)).toEqual({x: 0, y: 4});
  const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
  const rect = pane.getBoundingClientRect();
  // Painted on top rather than clipped by the 60px box.
  expect(
    pane.contains(
      popover.shadowRoot!.elementFromPoint(
        rect.left + 5,
        rect.bottom - 5
      ) as Node
    ) ||
      popover.contains(
        document.elementFromPoint(rect.left + 5, rect.bottom - 5) as Node
      )
  ).toBe(true);
});

it('follows its invoker when moved while open', async () => {
  document.body.innerHTML = `
    <div id="a" style="padding: 10px">
      <craft-popover distance="4">
        <button slot="invoker" type="button">Open</button>
        <div slot="content">Content</div>
      </craft-popover>
    </div>
    <div id="b" style="padding: 120px"></div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const invoker = popover.querySelector('button')!;
  await popover.show();

  document.querySelector('#b')!.append(popover);
  await popover.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(resolve));

  expect(popover.open).toBe(true);
  expect(offsetFromInvoker(popover, invoker)).toEqual({x: 0, y: 4});
});

it('closes on a close-overlay from its content, without passing it on', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <button slot="invoker" type="button">Open</button>
      <div slot="content"><button type="button" class="done">Done</button></div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const passedOn: Event[] = [];
  document.body.addEventListener('close-overlay', (event) =>
    passedOn.push(event)
  );
  await popover.show();

  popover
    .querySelector('.done')!
    .dispatchEvent(new Event('close-overlay', {bubbles: true, composed: true}));
  await popover.updateComplete;

  expect(popover.open).toBe(false);
  expect(passedOn).toEqual([]);
});

it('moves to a new anchor that keeps the same context element while open', async () => {
  document.body.innerHTML = `
    <textarea></textarea>
    <craft-popover distance="4">
      <div slot="content">Content</div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const textarea = document.querySelector('textarea')!;
  popover.anchor = {
    contextElement: textarea,
    getBoundingClientRect: () => new DOMRect(20, 20, 0, 10),
  };
  await popover.show();

  popover.anchor = {
    contextElement: textarea,
    getBoundingClientRect: () => new DOMRect(200, 150, 0, 10),
  };
  await popover.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(resolve));

  const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
  const {left, top} = pane.getBoundingClientRect();
  expect({x: Math.round(left), y: Math.round(top)}).toEqual({x: 200, y: 164});
});

it('opens without an error when removed before a pending show() updates', async () => {
  document.body.innerHTML = `
    <craft-popover>
      <button slot="invoker" type="button">Open</button>
      <div slot="content">Content</div>
    </craft-popover>
    <div id="elsewhere"></div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;

  const shown = popover.show();
  popover.remove();

  await expect(shown).resolves.toBeUndefined();

  document.querySelector('#elsewhere')!.append(popover);
  await popover.updateComplete;

  expect(
    popover
      .shadowRoot!.querySelector('.overlay-layer')!
      .matches(':popover-open')
  ).toBe(true);
});

it('treats a click on an invoker linked while open as inside, with manual set', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  document.body.innerHTML = `
    <button type="button" id="first">First</button>
    <button type="button" id="second">Second</button>
    <craft-popover manual for="first">
      <div slot="content">Content</div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.show();

  popover.for = 'second';
  await popover.updateComplete;
  await userEvent.click(page.getByRole('button', {name: 'Second'}));
  await vi.runOnlyPendingTimersAsync();
  await popover.updateComplete;

  expect(popover.open).toBe(true);
});

it.each([
  [
    'is linked to a wider invoker',
    (popover: CraftPopover) => (popover.for = 'wide'),
  ],
  [
    'has its invoker widened and is repositioned',
    (popover: CraftPopover) => {
      document.querySelector<HTMLElement>('#narrow')!.style.width = '300px';
      popover.reposition();
    },
  ],
])(
  'stays as wide as its invoker with match-invoker-width when it %s while open',
  async (_, change) => {
    document.body.innerHTML = `
      <button type="button" id="narrow" style="width: 100px">Narrow</button>
      <button type="button" id="wide" style="width: 300px">Wide</button>
      <craft-popover match-invoker-width for="narrow">
        <div slot="content">Hi</div>
      </craft-popover>`;
    const popover = document.querySelector<CraftPopover>('craft-popover')!;
    await popover.show();
    const pane = popover.shadowRoot!.querySelector('.popover-pane')!;
    expect(pane.getBoundingClientRect().width).toBe(100);

    change(popover);
    await popover.updateComplete;
    await new Promise((resolve) => requestAnimationFrame(resolve));

    expect(pane.getBoundingClientRect().width).toBe(300);
  }
);

it('follows an invoker linked while open when its scroll container scrolls', async () => {
  document.body.innerHTML = `
    <button type="button" id="first">First</button>
    <div id="scroller" style="height: 150px; overflow: auto">
      <div style="height: 400px; padding: 60px 20px 0">
        <button type="button" id="second">Second</button>
      </div>
    </div>
    <craft-popover distance="4" for="first">
      <div slot="content">Content</div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  const second = document.querySelector('#second')!;
  await popover.show();

  popover.for = 'second';
  await popover.updateComplete;
  await new Promise((resolve) => requestAnimationFrame(resolve));
  document.querySelector('#scroller')!.scrollTop = 40;

  await expect
    .poll(() => offsetFromInvoker(popover, second))
    .toEqual({x: 0, y: 4});
});

it('positions an open popover against an invoker slotted after it opened', async () => {
  document.body.innerHTML = `
    <div style="padding: 100px">
      <craft-popover distance="4">
        <div slot="content">Content</div>
      </craft-popover>
    </div>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.show();

  const invoker = document.createElement('button');
  invoker.type = 'button';
  invoker.slot = 'invoker';
  invoker.textContent = 'Open';
  popover.prepend(invoker);

  await expect
    .poll(() => offsetFromInvoker(popover, invoker))
    .toEqual({x: 0, y: 4});
});

it('binds the invoker its for names in the shadow root it moves into', async () => {
  document.body.innerHTML = `<div id="a"></div><div id="b"></div>`;
  const rootA = document.querySelector('#a')!.attachShadow({mode: 'open'});
  const rootB = document.querySelector('#b')!.attachShadow({mode: 'open'});
  rootA.innerHTML = `
    <button type="button" id="trigger">A</button>
    <craft-popover for="trigger"><div slot="content">Content</div></craft-popover>`;
  rootB.innerHTML = `<button type="button" id="trigger">B</button>`;
  const popover = rootA.querySelector<CraftPopover>('craft-popover')!;
  const buttonA = rootA.querySelector('button')!;
  const buttonB = rootB.querySelector('button')!;
  await popover.updateComplete;
  expect(buttonA.getAttribute('aria-expanded')).toBe('false');

  rootB.append(popover);

  await expect.poll(() => buttonB.getAttribute('aria-expanded')).toBe('false');
  expect(buttonA.hasAttribute('aria-expanded')).toBe(false);

  buttonA.click();
  await popover.updateComplete;
  expect(popover.open).toBe(false);

  buttonB.click();
  await popover.updateComplete;
  expect(popover.open).toBe(true);
});

function paneIsShown(popover: CraftPopover): boolean {
  return popover.shadowRoot!.querySelector('.popover-pane')!.checkVisibility();
}

function trigger(): HTMLButtonElement {
  const button = document.createElement('button');
  button.type = 'button';
  button.id = 'trigger';
  button.textContent = 'Open';
  return button;
}

it.each([
  [
    'its for names no element',
    '<craft-popover distance="4" for="trigger">',
    (popover: CraftPopover) => (popover.for = 'missing'),
    (popover: CraftPopover) => (popover.for = 'trigger'),
  ],
  [
    'its slotted invoker is removed',
    '<craft-popover distance="4">',
    (popover: CraftPopover) => popover.querySelector('#trigger')!.remove(),
    (popover: CraftPopover) =>
      popover.prepend(Object.assign(trigger(), {slot: 'invoker'})),
  ],
])(
  'hides while open when %s, and shows again once it has one',
  async (_, openTag, lose, regain) => {
    document.body.innerHTML = `
      <div style="padding: 100px">
        <button type="button" id="trigger" slot="invoker">Open</button>
        ${openTag}
          <div slot="content">Content</div>
        </craft-popover>
      </div>`;
    const popover = document.querySelector<CraftPopover>('craft-popover')!;
    const first = document.querySelector('#trigger')!;
    if (!popover.for) {
      popover.prepend(first);
    }
    await popover.show();
    expect(offsetFromInvoker(popover, first)).toEqual({x: 0, y: 4});

    lose(popover);

    await expect.poll(() => paneIsShown(popover)).toBe(false);
    expect(popover.open).toBe(true);

    regain(popover);

    await expect
      .poll(() =>
        offsetFromInvoker(popover, document.querySelector('#trigger')!)
      )
      .toEqual({x: 0, y: 4});
    expect(paneIsShown(popover)).toBe(true);
  }
);

it('stays hidden when opened with no invoker, and shows against a virtual anchor alone', async () => {
  document.body.innerHTML = `
    <craft-popover distance="4">
      <div slot="content">Content</div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.show();

  expect(paneIsShown(popover)).toBe(false);

  popover.anchor = {getBoundingClientRect: () => new DOMRect(200, 150, 0, 10)};
  await popover.updateComplete;

  await expect.poll(() => paneIsShown(popover)).toBe(true);
  const {left, top} = popover
    .shadowRoot!.querySelector('.popover-pane')!
    .getBoundingClientRect();
  expect({x: Math.round(left), y: Math.round(top)}).toEqual({x: 200, y: 164});
});

it.each([
  [
    'an invoker linked with for',
    `<button type="button">Before</button>
    <button type="button" id="trigger">Open</button>
    <craft-popover for="trigger">
      <div slot="content"><button type="button">Pick</button></div>
    </craft-popover>`,
  ],
  [
    'a slotted invoker',
    `<button type="button">Before</button>
    <craft-popover>
      <button slot="invoker" type="button">Open</button>
      <div slot="content"><button type="button">Pick</button></div>
    </craft-popover>`,
  ],
])(
  'closes when Shift+Tab moves focus from %s to an earlier control',
  async (_, markup) => {
    document.body.innerHTML = markup;
    const popover = document.querySelector<CraftPopover>('craft-popover')!;
    await popover.updateComplete;

    await userEvent.click(page.getByRole('button', {name: 'Open'}));
    expect(popover.open).toBe(true);
    await expect
      .element(page.getByRole('button', {name: 'Open'}))
      .toHaveFocus();

    await userEvent.keyboard('{Shift>}{Tab}{/Shift}');

    await expect.poll(() => popover.open).toBe(false);
    await expect
      .element(page.getByRole('button', {name: 'Before'}))
      .toHaveFocus();
  }
);

it('stays open when Tab moves focus from an invoker linked with for into its content', async () => {
  document.body.innerHTML = `
    <button type="button" id="trigger">Open</button>
    <craft-popover for="trigger">
      <div slot="content"><button type="button">Pick</button></div>
    </craft-popover>`;
  const popover = document.querySelector<CraftPopover>('craft-popover')!;
  await popover.updateComplete;

  await userEvent.click(page.getByRole('button', {name: 'Open'}));
  await userEvent.keyboard('{Tab}');
  await popover.updateComplete;

  await expect.element(page.getByRole('button', {name: 'Pick'})).toHaveFocus();
  expect(popover.open).toBe(true);
});
