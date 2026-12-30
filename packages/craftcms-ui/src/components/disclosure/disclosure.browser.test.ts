import {beforeEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import '../../styles/cp.css';
import '../button/button.js';
import '../icon/icon.js';
import './disclosure.js';
import type CraftDisclosure from './disclosure.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

async function settle() {
  for (const disclosure of document.querySelectorAll('craft-disclosure')) {
    await disclosure.updateComplete;
    await Promise.all(
      [...disclosure.querySelectorAll('craft-button')].map(
        (button) => button.updateComplete
      )
    );
  }
}

it.each([['ltr'], ['rtl']])(
  'starts the hairline at the disclosure’s start edge, not inset (%s)',
  async (dir) => {
    document.body.innerHTML = `
      <craft-disclosure label="Details" dir="${dir}" open>
        <div slot="content">Content</div>
      </craft-disclosure>`;
    const disclosure =
      document.querySelector<CraftDisclosure>('craft-disclosure')!;
    await disclosure.updateComplete;
    await settle();

    const content = disclosure.querySelector<HTMLElement>('[slot="content"]')!;
    const host = disclosure.getBoundingClientRect();
    const box = content.getBoundingClientRect();

    expect(getComputedStyle(content).borderInlineStartWidth).toBe('1px');
    if (dir === 'rtl') {
      expect(box.right).toBe(host.right);
    } else {
      expect(box.left).toBe(host.left);
    }
  }
);

it('puts the chevron after the label', async () => {
  document.body.innerHTML = `<craft-disclosure label="Details"></craft-disclosure>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;
  const invoker = disclosure.querySelector('craft-button')!;
  await invoker.updateComplete;
  await settle();

  const chevron = invoker.shadowRoot!.querySelector('craft-icon')!;
  const label = invoker.shadowRoot!.querySelector('.label')!;

  expect(chevron.closest('slot')?.getAttribute('name')).toBe('suffix');
  expect(chevron.getBoundingClientRect().left).toBeGreaterThan(
    label.getBoundingClientRect().left
  );
});

it('points the closed chevron left in right-to-left text', async () => {
  document.body.innerHTML = `<craft-disclosure label="Details" dir="rtl"></craft-disclosure>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;

  expect(disclosure.querySelector('craft-button')!.icon).toBe('chevron-left');

  disclosure.open = true;
  await disclosure.updateComplete;

  expect(disclosure.querySelector('craft-button')!.icon).toBe('chevron-down');
});

it('fires craft-hide and craft-show on itself as its slotted content toggles', async () => {
  document.body.innerHTML = `
    <craft-disclosure label="Details" open>
      <div slot="content">Content</div>
    </craft-disclosure>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  const onHost: string[] = [];
  const bubbled: string[] = [];
  for (const type of ['craft-show', 'craft-hide']) {
    disclosure.addEventListener(type, () => onHost.push(type));
    document.body.addEventListener(type, () => bubbled.push(type));
  }
  await disclosure.updateComplete;
  await settle();

  const invoker = disclosure.querySelector<HTMLElement>('[slot="invoker"]')!;
  invoker.click();
  await disclosure.updateComplete;
  invoker.click();
  await disclosure.updateComplete;

  expect(onHost).toEqual(['craft-hide', 'craft-show']);
  expect(bubbled).toEqual([]);
});

it('toggles from the keyboard, leaving focus on the invoker', async () => {
  document.body.innerHTML = `
    <craft-disclosure label="Details">
      <div slot="content"><a href="#inside">Inside</a></div>
    </craft-disclosure>
    <a href="#after">After</a>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;
  await settle();

  const invoker = disclosure.querySelector<HTMLElement>('[slot="invoker"]')!;
  invoker.focus();

  await userEvent.keyboard('{Enter}');
  await expect.poll(() => disclosure.open).toBe(true);
  expect(invoker.matches(':focus-within, :focus')).toBe(true);

  // The expanded content follows the invoker in the Tab order.
  await userEvent.keyboard('{Tab}');
  expect(document.activeElement?.textContent).toBe('Inside');

  invoker.focus();
  await userEvent.keyboard(' ');
  await expect.poll(() => disclosure.open).toBe(false);
  expect(invoker.matches(':focus-within, :focus')).toBe(true);

  // Collapsed content leaves the Tab order.
  await userEvent.keyboard('{Tab}');
  expect(document.activeElement?.textContent).toBe('After');
});

it('wires up an invoker and content slotted in after it connected', async () => {
  document.body.innerHTML = `
    <craft-disclosure>
      <button slot="invoker" type="button">More</button>
      <div slot="content">Old</div>
    </craft-disclosure>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;
  await settle();

  const invoker = document.createElement('button');
  invoker.slot = 'invoker';
  invoker.type = 'button';
  invoker.textContent = 'Details';
  const content = document.createElement('div');
  content.slot = 'content';
  content.textContent = 'New';
  const slotted = new Promise((resolve) =>
    disclosure
      .shadowRoot!.querySelector('slot[name="invoker"]')!
      .addEventListener('slotchange', resolve, {once: true})
  );
  disclosure.replaceChildren(invoker, content);
  await slotted;

  expect(invoker.getAttribute('aria-controls')).toBe(content.id);
  expect(invoker.getAttribute('aria-expanded')).toBe('false');
  expect(getComputedStyle(content).display).toBe('none');

  invoker.click();
  await disclosure.updateComplete;

  expect(disclosure.open).toBe(true);
  expect(getComputedStyle(content).display).not.toBe('none');
});

async function section(attributes = ''): Promise<{
  disclosure: CraftDisclosure;
  button: HTMLElement;
  content: HTMLElement;
  summary: HTMLElement;
}> {
  document.body.innerHTML = `
    <craft-disclosure label="Shipping" heading-level="3" appearance="plain" searchable ${attributes}>
      <p slot="summary">Weight, Box size</p>
      <div slot="content"><a href="#inside" id="inside">Weight</a></div>
    </craft-disclosure>
    <a href="#after">After</a>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;
  await settle();

  return {
    disclosure,
    button: disclosure.querySelector('craft-button')!,
    content: disclosure.querySelector('[slot="content"]')!,
    summary: disclosure.querySelector('[slot="summary"]')!,
  };
}

it('puts the default invoker in a heading, which is all a target', async () => {
  const {disclosure, button, content, summary} = await section();
  const heading = disclosure.querySelector('h3')!;

  expect(button.parentElement).toBe(heading);
  expect(button.getAttribute('aria-expanded')).toBe('false');
  expect(button.getAttribute('aria-controls')).toBe(content.id);
  expect(heading.hasAttribute('aria-expanded')).toBe(false);

  const {right, top, height} = disclosure.getBoundingClientRect();
  expect(height).toBeGreaterThan(24);
  expect(document.elementFromPoint(right - 4, top + 8)).toBe(button);

  // Its background reaches as far past the disclosure on both sides.
  const edges = disclosure.getBoundingClientRect();
  const target = button.getBoundingClientRect();
  expect(edges.left - target.left).toBeGreaterThan(0);
  expect(target.right - edges.right).toBeCloseTo(edges.left - target.left, 1);

  heading.style.color = 'rgb(1, 2, 3)';
  expect(getComputedStyle(button).color).toBe('rgb(1, 2, 3)');

  // Hovered, it keeps that color, on a fill tinted from it.
  await userEvent.hover(button);
  await expect
    .poll(() => getComputedStyle(button).backgroundColor)
    .not.toBe('rgba(0, 0, 0, 0)');
  expect(getComputedStyle(button).color).toBe('rgb(1, 2, 3)');
  const darkFill = getComputedStyle(button).backgroundColor;
  heading.style.color = 'rgb(200, 0, 0)';
  expect(getComputedStyle(button).color).toBe('rgb(200, 0, 0)');
  expect(getComputedStyle(button).backgroundColor).not.toBe(darkFill);
  await userEvent.unhover(button);
  heading.style.color = 'rgb(1, 2, 3)';

  // The label starts where the summary under it does, rather than in the middle.
  const label = document.createRange();
  label.selectNodeContents(button);
  expect(label.getBoundingClientRect().left).toBeCloseTo(
    summary.getBoundingClientRect().left,
    0
  );

  button.click();
  await disclosure.updateComplete;
  expect(disclosure.open).toBe(true);
  expect(button.getAttribute('aria-expanded')).toBe('true');
});

it('uses the button in a slotted heading as the trigger', async () => {
  document.body.innerHTML = `
    <craft-disclosure>
      <h2 slot="invoker"><button type="button">Shipping</button></h2>
      <div slot="content">Content</div>
    </craft-disclosure>`;
  const disclosure =
    document.querySelector<CraftDisclosure>('craft-disclosure')!;
  await disclosure.updateComplete;
  const button = disclosure.querySelector('button')!;

  expect(button.getAttribute('aria-expanded')).toBe('false');
  disclosure.querySelector('h2')!.click();
  await disclosure.updateComplete;
  expect(disclosure.open).toBe(false);

  button.click();
  await disclosure.updateComplete;
  expect(disclosure.open).toBe(true);
  expect(button.getAttribute('aria-expanded')).toBe('true');
});

it('describes the trigger with the summary only while the content is hidden', async () => {
  const {disclosure, button, summary} = await section();

  expect(summary.checkVisibility()).toBe(true);
  expect(button.getAttribute('aria-describedby')).toBe(summary.id);

  disclosure.show();
  await disclosure.updateComplete;
  expect(summary.checkVisibility()).toBe(false);
  expect(button.hasAttribute('aria-describedby')).toBe(false);

  // Its other descriptions stay put.
  button.setAttribute('aria-describedby', 'help');
  disclosure.hide();
  await disclosure.updateComplete;
  expect(button.getAttribute('aria-describedby')).toBe(`help ${summary.id}`);
  disclosure.show();
  await disclosure.updateComplete;
  expect(button.getAttribute('aria-describedby')).toBe('help');
});

it('hides searchable content without leaving room for it or a Tab stop', async () => {
  const {disclosure, button, content, summary} = await section();

  expect(content.getAttribute('hidden')).toBe('until-found');
  expect(content.getBoundingClientRect().height).toBe(0);
  expect(disclosure.getBoundingClientRect().bottom).toBeCloseTo(
    summary.getBoundingClientRect().bottom,
    0
  );

  button.focus();
  await userEvent.keyboard('{Tab}');
  expect(document.activeElement?.textContent).toBe('After');

  // Once it's no longer searchable, opening it still shows the content.
  disclosure.searchable = false;
  await disclosure.updateComplete;
  disclosure.show();
  await disclosure.updateComplete;
  expect(content.hasAttribute('hidden')).toBe(false);
  expect(content.getBoundingClientRect().height).toBeGreaterThan(0);
});

it('opens when the browser finds something in searchable content', async () => {
  const {disclosure, content} = await section();

  // Going to a fragment reveals hidden="until-found" content as finding text does.
  location.hash = '#inside';

  await expect.poll(() => disclosure.open).toBe(true);
  await disclosure.updateComplete;
  expect(content.hasAttribute('hidden')).toBe(false);
  expect(disclosure.querySelector('#inside')!.checkVisibility()).toBe(true);
  history.replaceState(null, '', location.pathname);
});

it('wraps a long heading', async () => {
  const {disclosure} = await section();
  // The button's background reaches into the padding.
  document.body.style.cssText =
    'box-sizing: border-box; width: 320px; padding-inline: 16px;';
  const before = disclosure.querySelector('h3')!.getBoundingClientRect().height;
  disclosure.label = 'Shipping and handling '.repeat(5);
  await disclosure.updateComplete;
  await settle();

  expect(
    disclosure.querySelector('h3')!.getBoundingClientRect().height
  ).toBeGreaterThan(before);
  expect(document.body.scrollWidth).toBeLessThanOrEqual(320);
  document.body.style.cssText = '';
});
