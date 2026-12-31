import {html} from 'lit';
import {unsafeSVG} from 'lit/directives/unsafe-svg.js';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {contrast, isPainted} from '../../../test/contrast';
import {deepActiveElement} from '../../../test/deep-active';
import {pixels} from '../../../test/pixels';
import {defaultIconResolver, setIconResolver} from '../../utilities/icons.js';
import type CraftTooltip from '../tooltip/tooltip.js';
import type CraftInfoIcon from './info-icon.js';
import './info-icon.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

afterEach(async () => {
  const {cdp} = await import('vite-plus/test/browser');
  await cdp().send('Emulation.setEmulatedMedia', {features: []});
  setIconResolver(defaultIconResolver);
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
  await userEvent.keyboard('{Escape}');
  await expect.poll(() => tooltip.open).toBe(false);
  expect(checkbox.checked).toBe(false);

  await userEvent.click(document.querySelector('label')!, {
    position: {x: 2, y: 2},
  });
  expect(checkbox.checked).toBe(true);
});

async function toggletip() {
  const {page, userEvent} = await import('vite-plus/test/browser');
  document.body.innerHTML = `<craft-info-icon label="More info about Data caches">Anything <em>cached</em> with the cache component</craft-info-icon><button type="button">Next</button>`;
  const element = document.querySelector<CraftInfoIcon>('craft-info-icon')!;
  await element.updateComplete;
  const tooltip =
    element.shadowRoot!.querySelector<CraftTooltip>('craft-tooltip')!;
  const button = page.getByRole('button', {
    name: 'More info about Data caches',
  });
  const status = () =>
    element.shadowRoot!.querySelector('[role="status"]')?.textContent ?? null;
  const buttonHasFocus = () => deepActiveElement() === button.element();

  return {page, userEvent, element, tooltip, button, status, buttonHasFocus};
}

it('announces its text from a status region when pressed, rather than describing its button', async () => {
  const {page, userEvent, tooltip, button, status, buttonHasFocus} =
    await toggletip();

  await expect.element(button).toHaveAccessibleDescription('');
  expect(status()).toBe('');

  await userEvent.keyboard('{Tab}');
  await expect.poll(buttonHasFocus).toBe(true);
  await userEvent.keyboard(' ');

  await expect.poll(() => tooltip.open).toBe(true);
  await expect.poll(status).toBe('Anything cached with the cache component');
  await expect.element(button).toHaveAccessibleDescription('');
  await expect.element(button).not.toHaveAttribute('aria-expanded');
  expect(page.getByRole('tooltip').elements()).toHaveLength(0);
});

it('announces its text again when pressed while open, and stays open', async () => {
  const {userEvent, element, tooltip, status} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard('{Enter}');
  await expect.poll(status).toBe('Anything cached with the cache component');

  const region = element.shadowRoot!.querySelector('[role="status"]')!;
  const seen: string[] = [];
  const observer = new MutationObserver(() =>
    seen.push(region.textContent ?? '')
  );
  observer.observe(region, {
    childList: true,
    characterData: true,
    subtree: true,
  });

  await userEvent.keyboard('{Enter}');
  await expect.poll(status).toBe('Anything cached with the cache component');
  observer.disconnect();

  expect(seen).toContain('');
  expect(seen.at(-1)).toBe('Anything cached with the cache component');
  expect(tooltip.open).toBe(true);
});

it('clears its status region and keeps focus on its button when Escape closes it', async () => {
  const {userEvent, tooltip, status, buttonHasFocus} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard(' ');
  await expect.poll(status).toBe('Anything cached with the cache component');

  await userEvent.keyboard('{Escape}');

  await expect.poll(() => tooltip.open).toBe(false);
  expect(status()).toBe('');
  expect(buttonHasFocus()).toBe(true);
});

it('closes when focus moves to another control', async () => {
  const {page, userEvent, tooltip, status} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard(' ');
  await expect.poll(() => tooltip.open).toBe(true);

  await userEvent.keyboard('{Tab}');

  await expect.element(page.getByRole('button', {name: 'Next'})).toHaveFocus();
  await expect.poll(() => tooltip.open).toBe(false);
  expect(status()).toBe('');
});

it('exposes its button as disabled, and doesn’t open, when disabled', async () => {
  const {page, userEvent, element, tooltip, status} = await toggletip();
  element.disabled = true;
  await element.updateComplete;

  const button = page.getByRole('button', {
    name: 'More info about Data caches',
    disabled: true,
  });
  await expect.element(button).toBeInTheDocument();

  await userEvent.click(button, {force: true});
  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard(' ');
  await userEvent.keyboard('{Enter}');
  await new Promise((resolve) => setTimeout(resolve, 300));

  expect(tooltip.open).toBe(false);
  expect(status()).toBe('');

  element.disabled = false;
  await element.updateComplete;
  await expect
    .element(
      page.getByRole('button', {
        name: 'More info about Data caches',
        disabled: false,
      })
    )
    .toBeInTheDocument();
});

it('opens only on a press, never on hover or keyboard focus', async () => {
  const {userEvent, tooltip, button, buttonHasFocus} = await toggletip();

  await userEvent.hover(button);
  await userEvent.keyboard('{Tab}');
  await expect.poll(buttonHasFocus).toBe(true);
  // Longer than craft-tooltip's 200 ms hover delay.
  await new Promise((resolve) => setTimeout(resolve, 400));

  expect(tooltip.open).toBe(false);
});

/**
 * A press on another icon already closes this one, as a click outside it or
 * focus moving away, so this opens the second from code, which does neither.
 */
it('closes any other info icon when it opens', async () => {
  const {page, userEvent} = await import('vite-plus/test/browser');
  document.body.innerHTML = `
    <craft-info-icon label="More info about Data caches">Anything cached</craft-info-icon>
    <craft-info-icon label="More info about Asset caches">Thumbnails</craft-info-icon>`;
  const [first, second] = Array.from(
    document.querySelectorAll<CraftInfoIcon>('craft-info-icon')
  ) as [CraftInfoIcon, CraftInfoIcon];
  await Promise.all([first.updateComplete, second.updateComplete]);
  const tooltipOf = (element: CraftInfoIcon) =>
    element.shadowRoot!.querySelector<CraftTooltip>('craft-tooltip')!;

  await userEvent.click(
    page.getByRole('button', {name: 'More info about Data caches'})
  );
  await expect.poll(() => tooltipOf(first).open).toBe(true);

  await tooltipOf(second).show();

  expect(tooltipOf(second).open).toBe(true);
  await expect.poll(() => tooltipOf(first).open).toBe(false);
});

it('leaves focus on its button when a press opens it', async () => {
  const {userEvent, tooltip, buttonHasFocus} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard('{Enter}');
  await expect.poll(() => tooltip.open).toBe(true);

  expect(buttonHasFocus()).toBe(true);
});

it('clears its status region a while after announcing, and stays open', async () => {
  const {userEvent, tooltip, status} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard(' ');
  await expect.poll(status).toBe('Anything cached with the cache component');

  await expect.poll(status, {timeout: 7000}).toBe('');
  expect(tooltip.open).toBe(true);
});

it('keeps its own name, with no description, while open', async () => {
  const {userEvent, tooltip, button} = await toggletip();

  await userEvent.keyboard('{Tab}');
  await userEvent.keyboard(' ');
  await expect.poll(() => tooltip.open).toBe(true);

  await expect
    .element(button)
    .toHaveAccessibleName('More info about Data caches');
  await expect.element(button).toHaveAccessibleDescription('');
});

/**
 * The surfaces info icons sit on: those a field's label can sit on, as in
 * `field.browser.test.ts`, which is where most of them are.
 */
const surfaces = [
  '--c-surface-default',
  '--c-surface-sunken',
  '--c-surface-page',
  '--c-surface-details',
];

/** An info icon on `surface`, after a button to Tab from. */
async function onSurface(theme: string, surface = '--c-surface-default') {
  const {page, userEvent} = await import('vite-plus/test/browser');
  await page.viewport(414, 720);
  await import('../../styles/cp.css');
  // Tests can't fetch the icon set, so this stands in for the glyph. It's
  // filled with the icon's color, as fetched icons are.
  setIconResolver(
    () =>
      html`${unsafeSVG(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" fill="currentColor" part="svg"><rect width="16" height="16"/></svg>'
      )}`
  );
  document.body.innerHTML = `
    <div data-theme="${theme}" style="background-color: var(${surface}); padding: 2rem">
      <button type="button">Before</button>
      <craft-info-icon label="More info about Data caches">Anything cached</craft-info-icon>
    </div>`;
  const element = document.querySelector<CraftInfoIcon>('craft-info-icon')!;
  await element.updateComplete;
  const button =
    element.shadowRoot!.querySelector<HTMLElement>('craft-button')!;
  const background = getComputedStyle(
    document.querySelector('[data-theme]')!
  ).backgroundColor;
  // A misspelled surface paints nothing, and would be measured as white.
  expect(isPainted(background), surface).toBe(true);

  return {userEvent, element, button, background};
}

/**
 * The contrast of the glyph as painted, between the pixel at its center and
 * one beside it inside its button, once its SVG has loaded and drawn.
 */
async function paintedContrast(element: CraftInfoIcon): Promise<number> {
  const icon = element.shadowRoot!.querySelector('craft-icon')!;
  await vi.waitFor(() => {
    const svg = icon.shadowRoot?.querySelector('svg');
    expect(svg?.getBoundingClientRect().width).toBeGreaterThan(0);
  });
  const button = element.shadowRoot!.querySelector('craft-button')!;
  const glyph = icon.shadowRoot!.querySelector('svg')!.getBoundingClientRect();
  const box = button.getBoundingClientRect();
  const image = await pixels(button);
  const center = image.atPoint(
    glyph.left + glyph.width / 2,
    glyph.top + glyph.height / 2
  );
  // Between the button's edge and the glyph, clear of a forced-colors border.
  const beside = image.atPoint(
    (box.left + glyph.left) / 2 + 1,
    glyph.top + glyph.height / 2
  );

  return contrast(center, beside);
}

describe.each(['light', 'dark'])('in the %s theme', (theme) => {
  it.for(surfaces)(
    'rings its keyboard-focused button at 3:1 on %s',
    async (surface) => {
      const {userEvent, element, button, background} = await onSurface(
        theme,
        surface
      );

      document.querySelector<HTMLElement>('button')!.focus();
      await userEvent.keyboard('{Tab}');
      const ring = getComputedStyle(button);

      expect(element.shadowRoot!.activeElement).toBe(button);
      expect(ring.outlineStyle).toBe('solid');
      expect(contrast(ring.outlineColor, background)).toBeGreaterThanOrEqual(3);
    }
  );

  it.for(surfaces)('paints its icon at 3:1 on %s', async (surface) => {
    const {element} = await onSurface(theme, surface);

    expect(await paintedContrast(element)).toBeGreaterThanOrEqual(3);
  });
});

it('keeps its icon and focus ring visible in forced colors mode', async () => {
  const {cdp} = await import('vite-plus/test/browser');
  await cdp().send('Emulation.setEmulatedMedia', {
    features: [{name: 'forced-colors', value: 'active'}],
  });
  const {userEvent, element, button, background} = await onSurface('light');

  document.querySelector<HTMLElement>('button')!.focus();
  await userEvent.keyboard('{Tab}');
  const ring = getComputedStyle(button);

  expect(matchMedia('(forced-colors: active)').matches).toBe(true);
  expect(ring.outlineStyle).not.toBe('none');
  expect(contrast(ring.outlineColor, background)).toBeGreaterThanOrEqual(3);

  // Blurred, so the ring isn't drawn over what's measured.
  (deepActiveElement() as HTMLElement | null)?.blur();
  expect(await paintedContrast(element)).toBeGreaterThanOrEqual(3);
});
