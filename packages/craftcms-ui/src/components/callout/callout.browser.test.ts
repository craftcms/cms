import {beforeEach, expect, it} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser';
import './callout.js';
import '../button/button.js';
import type CraftCallout from './callout.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

it('shows its label as the title, with no native tooltip to repeat it', async () => {
  document.body.innerHTML = `
    <craft-callout label="Heads up">Your draft was withdrawn.</craft-callout>
  `;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;

  await expect.element(page.getByText('Heads up')).toBeVisible();
  expect(callout.hasAttribute('title')).toBe(false);
  expect(callout.title).toBe('');
});

it('shows its title as bold text, not a heading', async () => {
  document.body.innerHTML = `
    <craft-callout label="Heads up">Your draft was withdrawn.</craft-callout>
  `;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;

  await expect.element(page.getByText('Heads up')).toBeVisible();
  await expect.element(page.getByRole('heading')).not.toBeInTheDocument();
});

function firstLineCenter(node: Node): number {
  const range = document.createRange();
  range.selectNodeContents(node);
  const [first] = [...range.getClientRects()].sort((a, b) => a.top - b.top);
  return (first!.top + first!.bottom) / 2;
}

it.each([
  [
    'one line of text beside a taller action',
    `<craft-callout icon="info" style="inline-size: 30rem">
      Withdrawn from review.
      <craft-button slot="action" size="small">Resubmit</craft-button>
    </craft-callout>`,
    'description',
  ],
  [
    'text that wraps',
    `<craft-callout icon="info" style="inline-size: 12rem">
      This draft was withdrawn from review. Resubmit it when your edits are
      ready.
    </craft-callout>`,
    'description',
  ],
  [
    'a title',
    `<craft-callout icon="info" label="Heads up" style="inline-size: 12rem">
      This draft was withdrawn from review. Resubmit it when your edits are
      ready.
    </craft-callout>`,
    'title',
  ],
  [
    'a slotted heading larger than the body',
    `<craft-callout icon="info" style="inline-size: 12rem">
      <h2 slot="title" style="margin: 0; font-size: 1.5em; line-height: 1.2">
        Your draft was withdrawn
      </h2>
      Resubmit it when your edits are ready.
    </craft-callout>`,
    'heading',
  ],
])(
  'centers its icon on the first line of %s',
  async (_case, markup, firstLine) => {
    document.body.innerHTML = markup;
    const callout = document.querySelector<CraftCallout>('craft-callout')!;
    await callout.updateComplete;
    await new Promise((resolve) => requestAnimationFrame(resolve));

    const icon = callout
      .shadowRoot!.querySelector('craft-icon')!
      .getBoundingClientRect();
    const text =
      firstLine === 'title'
        ? callout.shadowRoot!.querySelector('.callout__title')!
        : firstLine === 'heading'
          ? callout.querySelector('h2')!
          : callout.firstChild!;

    expect(
      Math.abs((icon.top + icon.bottom) / 2 - firstLineCenter(text))
    ).toBeLessThanOrEqual(0.5);
  }
);

it.each([
  ['beside its body when they both fit', '36rem', false],
  ['below its body when they don’t both fit', '20rem', true],
])('puts its action %s', async (_case, width, below) => {
  document.body.innerHTML = `
    <div style="inline-size: ${width}">
      <craft-callout icon="info">
        Showing your unsaved changes.
        <div slot="action" style="display: flex; flex-wrap: wrap; gap: 0.5rem">
          <craft-button size="small">Compare changes</craft-button>
          <craft-button size="small">Discard changes</craft-button>
        </div>
      </craft-callout>
    </div>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const body = callout
    .shadowRoot!.querySelector('.callout__body')!
    .getBoundingClientRect();
  const action = callout
    .shadowRoot!.querySelector('.callout__action')!
    .getBoundingClientRect();

  expect(action.top >= body.bottom).toBe(below);
});

it('sits its action as far from the end edge as from the top', async () => {
  document.body.innerHTML = `
    <craft-callout>
      Showing your unsaved changes.
      <craft-button slot="action" size="small">Review</craft-button>
    </craft-callout>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const box = callout
    .shadowRoot!.querySelector('.callout')!
    .getBoundingClientRect();
  const action = callout
    .querySelector('[slot="action"]')!
    .getBoundingClientRect();

  expect(Math.round(box.right - action.right)).toBe(
    Math.round(box.bottom - action.bottom)
  );
});

it('keeps a dismiss button beside the first line, however narrow', async () => {
  document.body.innerHTML = `
    <div style="inline-size: 12rem">
      <craft-callout icon="info">
        Changing this handle breaks every template that uses it.
        <craft-button slot="dismiss" size="small" icon="xmark" aria-label="Dismiss"></craft-button>
      </craft-callout>
    </div>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const body = callout
    .shadowRoot!.querySelector('.callout__body')!
    .getBoundingClientRect();
  const dismiss = callout
    .shadowRoot!.querySelector('.callout__dismiss')!
    .getBoundingClientRect();

  expect(dismiss.left).toBeGreaterThanOrEqual(body.right);
  expect(dismiss.top).toBe(body.top);
});

it('adds no space for an empty action, however narrow', async () => {
  document.body.innerHTML = `
    <div style="inline-size: 8rem">
      <craft-callout icon="info">Showing your unsaved changes.</craft-callout>
    </div>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const base = callout
    .shadowRoot!.querySelector('.callout')!
    .getBoundingClientRect();
  const body = callout
    .shadowRoot!.querySelector('.callout__body')!
    .getBoundingClientRect();
  const {paddingBlockEnd, borderBlockEndWidth} = getComputedStyle(
    callout.shadowRoot!.querySelector('.callout')!
  );

  expect(
    base.bottom -
      body.bottom -
      parseFloat(paddingBlockEnd) -
      parseFloat(borderBlockEndWidth)
  ).toBeCloseTo(0, 0);
});

it.each([
  // Taller than the gap between wrapped lines.
  ['', '14px', '8px'],
  // Scales with the text.
  ['', '28px', '16px'],
  // An inline pill's line height sets its height.
  ['inline', '14px', '0px'],
  // An explicit padding still wins, inline too.
  ['inline padding="sm"', '14px', '2px'],
  // An explicit padding still wins.
  ['padding="sm"', '14px', '2px'],
])('pads the block axis (%s at %s)', async (attrs, fontSize, expected) => {
  document.body.innerHTML = `
    <div style="--c-spacing: 4px; --c-spacing-sm: 2px; font-size: ${fontSize}">
      <craft-callout ${attrs}>Showing your unsaved changes.</craft-callout>
    </div>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const {paddingBlockStart, paddingBlockEnd} = getComputedStyle(
    callout.shadowRoot!.querySelector('.callout')!
  );

  expect([paddingBlockStart, paddingBlockEnd]).toEqual([expected, expected]);
});

it('flows with the text around it when inline', async () => {
  document.body.innerHTML = `
    <p style="inline-size: 30rem">
      Before <craft-callout inline>Unsaved</craft-callout> after.
    </p>`;
  const callout = document.querySelector<CraftCallout>('craft-callout')!;
  await callout.updateComplete;
  const base = callout.shadowRoot!.querySelector('.callout')!;

  expect(getComputedStyle(base).display).toBe('inline-flex');
  expect(base.getBoundingClientRect().width).toBeLessThan(
    document.querySelector('p')!.getBoundingClientRect().width / 2
  );
});
