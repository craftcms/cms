import {beforeEach, expect, it} from 'vite-plus/test';
import '../styles/cp.css';
import './badge/badge.js';
import './button/button.js';
import './card/card.js';
import './checkbox/checkbox.js';
import './chip/chip.js';
import './input-color/input-color.js';
import './input-date-time/input-date-time.js';
import './input-search/input-search.js';
import './input/input.js';
import './radio-group/radio-group.js';
import './radio/radio.js';
import './select/select.js';
import './switch/switch.js';

async function render(css: string, html: string) {
  document.body.innerHTML = `<div style="${css}; font: 12px/1 sans-serif">${html}</div>`;

  for (const element of document.querySelectorAll<
    HTMLElement & {updateComplete?: Promise<unknown>}
  >('*')) {
    await element.updateComplete;
  }

  return (selector: string) =>
    document.querySelector(selector)!.getBoundingClientRect().height;
}

beforeEach(() => {
  document.body.innerHTML = '';
});

it.each([
  ['', {small: 24, medium: 32, large: 44}],
  ['--c-form-control-height: 48px', {small: 36, medium: 48, large: 66}],
  ['--c-size-control-sm: 28px', {small: 28, medium: 32, large: 44}],
])('lines up a row of each size with "%s"', async (css, heights) => {
  for (const [size, height] of Object.entries(heights)) {
    const measure = await render(
      css,
      `<craft-button size="${size}">Go</craft-button>
       <craft-input size="${size}" label="Name"></craft-input>`
    );

    expect(
      [measure('craft-button'), measure('craft-input > input')],
      size
    ).toEqual([height, height]);
  }
});

it('lines up everything that can share a row', async () => {
  const measure = await render(
    '--c-form-control-height: 48px',
    `<craft-button>Go</craft-button>
     <craft-button icon="gear" aria-label="Settings"></craft-button>
     <craft-input label="Name"></craft-input>
     <craft-input-search label="Search"></craft-input-search>
     <craft-select label="Class"><select slot="input"><option>One</option></select></craft-select>
     <craft-input-date-time label="Date"></craft-input-date-time>
     <craft-chip size="medium">Chip</craft-chip>
     <craft-radio-group label="View" appearance="buttons"><craft-radio label="A" value="a"></craft-radio></craft-radio-group>`
  );

  for (const selector of [
    'craft-button',
    'craft-button[icon]',
    'craft-input > input',
    'craft-input-search > input',
    'craft-select > select',
    'craft-input-date-time',
    'craft-radio',
  ]) {
    expect(measure(selector), selector).toBe(48);
  }

  const chip = document
    .querySelector('craft-chip')!
    .shadowRoot!.querySelector('.cp-chip')!;
  expect(chip.getBoundingClientRect().height).toBe(48);
});

it('lets a component break from the row', async () => {
  const measure = await render(
    '--c-form-control-height: 48px; --c-button-height: 40px',
    `<craft-button>Go</craft-button>
     <craft-button size="small">Go</craft-button>
     <craft-input label="Name"></craft-input>`
  );

  expect(measure('craft-button')).toBe(40);
  expect(measure('craft-button[size=small]')).toBe(30);
  expect(measure('craft-input > input')).toBe(48);
});

it('leaves badges, card headers, checkboxes, radios and switches alone', async () => {
  const measure = await render(
    '--c-form-control-height: 48px; --c-size-control-xs: 30px; --c-size-control-sm: 30px',
    `<craft-badge>Badge</craft-badge>
     <craft-badge size="small">Badge</craft-badge>
     <craft-card label="Card"></craft-card>
     <craft-checkbox label="Checkbox"></craft-checkbox>
     <craft-radio label="Radio"></craft-radio>
     <craft-switch label="Switch"></craft-switch>`
  );

  expect(measure('craft-checkbox > input')).toBe(16);
  expect(measure('craft-radio > input')).toBe(16);
  expect(measure('craft-switch-button')).toBe(24);

  const inside = (host: string, selector: string) =>
    document
      .querySelector(host)!
      .shadowRoot!.querySelector(selector)!
      .getBoundingClientRect().height;
  expect(inside('craft-badge', '.badge')).toBe(24);
  expect(inside('craft-badge[size=small]', '.badge')).toBe(16);
  expect(inside('craft-card', '.card__header')).toBe(31);
});
