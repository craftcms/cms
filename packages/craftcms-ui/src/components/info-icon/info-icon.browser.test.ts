import {beforeEach, expect, it} from 'vite-plus/test';
import type CraftTooltip from '../tooltip/tooltip.js';
import type CraftInfoIcon from './info-icon.js';
import './info-icon.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

it('hides its tooltip on a click outside it, but not on one inside it', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  const outside = document.createElement('p');
  outside.textContent = 'Elsewhere on the page';
  const element = document.createElement('craft-info-icon') as CraftInfoIcon;
  element.textContent = 'Shown in the entry index.';
  document.body.append(outside, element);
  await element.updateComplete;

  const tooltip =
    element.shadowRoot!.querySelector<CraftTooltip>('craft-tooltip')!;
  const button = element.shadowRoot!.querySelector('craft-button')!;

  await userEvent.click(button);
  await expect.poll(() => tooltip.open).toBe(true);

  tooltip.dispatchEvent(
    new PointerEvent('pointerdown', {bubbles: true, composed: true})
  );
  await tooltip.updateComplete;
  expect(tooltip.open).toBe(true);

  await userEvent.click(outside);
  await expect.poll(() => tooltip.open).toBe(false);
});

it('gives the button a target of at least 24×24 CSS px, all of which opens it', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  await import('../../styles/cp.css');
  const element = document.createElement('craft-info-icon') as CraftInfoIcon;
  element.textContent = 'Shown in the entry index.';
  document.body.append(element);
  await element.updateComplete;

  const tooltip =
    element.shadowRoot!.querySelector<CraftTooltip>('craft-tooltip')!;
  const button = element.shadowRoot!.querySelector('craft-button')!;
  const box = button.getBoundingClientRect();

  expect(box.width).toBeGreaterThanOrEqual(24);
  expect(box.height).toBeGreaterThanOrEqual(24);

  // Playwright measures `position` from inside the border, so these are the
  // last pixel of the 24px box on the right and at the bottom.
  for (const position of [
    {x: button.clientWidth, y: button.clientHeight / 2},
    {x: button.clientWidth / 2, y: button.clientHeight},
  ]) {
    await userEvent.click(button, {position});
    await expect.poll(() => tooltip.open).toBe(true);
    await userEvent.keyboard('{Escape}');
    await expect.poll(() => tooltip.open).toBe(false);
  }
});

it('shows the help cursor over its button', async () => {
  const element = document.createElement('craft-info-icon') as CraftInfoIcon;
  element.textContent = 'Shown in the entry index.';
  document.body.append(element);
  await element.updateComplete;

  const button = element.shadowRoot!.querySelector('craft-button')!;

  expect(getComputedStyle(button).cursor).toBe('help');
});

it('opens its tooltip inside a checkbox’s label without toggling the checkbox', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  document.body.innerHTML = `<input type="checkbox" id="cb"><label for="cb">Data caches <craft-info-icon>Anything cached</craft-info-icon></label>`;
  const element = document.querySelector<CraftInfoIcon>('craft-info-icon')!;
  const checkbox = document.querySelector<HTMLInputElement>('#cb')!;
  await element.updateComplete;
  const tooltip =
    element.shadowRoot!.querySelector<CraftTooltip>('craft-tooltip')!;

  await userEvent.click(element.shadowRoot!.querySelector('craft-button')!);
  await expect.poll(() => tooltip.open).toBe(true);
  expect(checkbox.checked).toBe(false);

  await userEvent.keyboard(' ');
  await expect.poll(() => tooltip.open).toBe(false);
  expect(checkbox.checked).toBe(false);

  await userEvent.click(document.querySelector('label')!, {
    position: {x: 2, y: 2},
  });
  expect(checkbox.checked).toBe(true);
});
