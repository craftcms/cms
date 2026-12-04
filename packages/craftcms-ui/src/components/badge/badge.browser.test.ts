import {beforeAll, beforeEach, describe, expect, it} from 'vite-plus/test';
import {contrast, loadTokens} from '../../../test/contrast';
import {Color} from '@src/constants/colors';
import {statusFills, statusVariant} from '@src/constants/statuses';
import {Variant} from '@src/constants/variants';
import './badge.js';
import '../icon/icon.js';
import type CraftBadge from './badge.js';

const fills = [
  ...new Set([...Object.values(Color), ...statusFills, Variant.Warning]),
];

beforeAll(loadTokens);

beforeEach(() => {
  document.body.innerHTML = '';
});

async function render(theme: string, fill: string): Promise<CraftBadge> {
  document.body.innerHTML = `
    <div data-theme="${theme}">
      <craft-badge fill="${fill}">Label</craft-badge>
    </div>`;
  const badge = document.querySelector('craft-badge')!;
  await badge.updateComplete;
  await badge.shadowRoot!.querySelector('craft-indicator')!.updateComplete;

  return badge;
}

function dotOf(badge: CraftBadge): HTMLElement {
  return badge
    .shadowRoot!.querySelector('craft-indicator')!
    .shadowRoot!.querySelector<HTMLElement>('.indicator')!;
}

it('leaves the default indicator unnamed, so the label is announced once', async () => {
  const badge = await render('light', 'emerald');
  const dot = dotOf(badge);

  expect(dot.getAttribute('role')).toBeNull();
  expect(dot.getAttribute('aria-label')).toBeNull();
});

describe.each(['light', 'dark'])('in the %s theme', (theme) => {
  it('sets the label at 4.5:1 against the badge for every fill', async () => {
    for (const fill of fills) {
      const badge = await render(theme, fill);
      const style = getComputedStyle(
        badge.shadowRoot!.querySelector('.badge')!
      );

      expect(
        contrast(style.color, style.backgroundColor),
        fill
      ).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('draws the indicator at 3:1 against the badge for every fill', async () => {
    for (const fill of fills) {
      const badge = await render(theme, fill);
      const surface = getComputedStyle(
        badge.shadowRoot!.querySelector('.badge')!
      ).backgroundColor;
      const dot = getComputedStyle(dotOf(badge));
      const edge =
        dot.borderTopColor === 'rgba(0, 0, 0, 0)'
          ? dot.backgroundColor
          : dot.borderTopColor;

      expect(contrast(edge, surface), fill).toBeGreaterThanOrEqual(3);
    }
  });

  it('tints a status badge’s pill in the variant that shares its colors', async () => {
    const pill = async (fill: string) =>
      getComputedStyle(
        (await render(theme, fill)).shadowRoot!.querySelector('.badge')!
      ).backgroundColor;
    const gray = await pill('gray');

    for (const [fill, variant] of [
      ['live', Variant.Success],
      ['enabled', Variant.Success],
      ['pending', Variant.Info],
      ['expired', Variant.Danger],
      ['disabled', Variant.Neutral],
    ] as const) {
      expect(statusVariant(fill), fill).toBe(variant);
      const variantPill = await pill(variant);

      // A variant that resolved to nothing would fall back to the gray pill.
      if (variant !== Variant.Neutral) {
        expect(variantPill, variant).not.toBe(gray);
      }
      expect(await pill(fill), fill).toBe(variantPill);
    }
  });
});

it.each([
  ['small', '--c-size-control-xs'],
  ['medium', '--c-size-control-sm'],
])('makes a %s labeled badge as tall as %s', async (size, token) => {
  document.body.innerHTML = `
    <span class="probe" style="display: block; block-size: var(${token})"></span>
    <craft-badge size="${size}" no-prefix>3/10</craft-badge>`;
  const badge = document.querySelector('craft-badge')!;
  await badge.updateComplete;

  expect(
    badge.shadowRoot!.querySelector('.badge')!.getBoundingClientRect().height
  ).toBe(document.querySelector('.probe')!.getBoundingClientRect().height);
});

it.each([
  ['small', '--c-size-icon-xs'],
  ['medium', '--c-size-icon-sm'],
])('sizes a %s badge’s icons to %s', async (size, token) => {
  document.body.innerHTML = `
    <span class="probe" style="display: block; block-size: var(${token})"></span>
    <craft-badge size="${size}" fill="success">
      <craft-icon slot="prefix" name="check"></craft-icon>Applied
    </craft-badge>`;
  const badge = document.querySelector('craft-badge')!;
  await badge.updateComplete;
  const probe = document.querySelector('.probe')!.getBoundingClientRect();

  // The probe resolves the token, so a missing one can't pass as 0 = 0.
  expect(probe.height).toBeGreaterThan(0);
  expect(
    badge.querySelector('craft-icon')!.getBoundingClientRect().height
  ).toBe(probe.height);
});

it('lifts white off the page in the dark theme, and draws black a shade darker', async () => {
  const fill = async (theme: string, color: string) =>
    getComputedStyle(
      (await render(theme, color)).shadowRoot!.querySelector('.badge')!
    ).backgroundColor;
  const againstBlack = async (theme: string, color: string) =>
    contrast(await fill(theme, color), '#000');

  document.body.innerHTML = `<div data-theme="dark"><span class="probe" style="color: var(--c-surface-default)"></span></div>`;
  const page = contrast(
    getComputedStyle(document.querySelector('.probe')!).color,
    '#000'
  );

  expect(await againstBlack('dark', 'white')).toBeGreaterThan(page);
  expect(await againstBlack('light', 'white')).toBe(21);
  expect(await againstBlack('dark', 'black')).toBeLessThan(
    await againstBlack('light', 'black')
  );
});

it('draws icons white in a dark neutral badge, but keeps tints and icon colors', async () => {
  const iconColor = async (theme: string, fill: string, style = '') => {
    document.body.innerHTML = `
      <div data-theme="${theme}">
        <craft-badge fill="${fill}">
          <craft-icon slot="prefix" style="${style}"></craft-icon>Label
        </craft-badge>
      </div>`;
    const badge = document.querySelector('craft-badge')!;
    await badge.updateComplete;

    const surface = getComputedStyle(
      badge.shadowRoot!.querySelector('.badge')!
    );

    return [
      getComputedStyle(badge.querySelector('craft-icon')!).color,
      surface.color,
      surface.backgroundColor,
    ];
  };
  const white = 'rgb(255, 255, 255)';

  const [darkGray, darkGrayLabel, darkGrayFill] = await iconColor(
    'dark',
    'gray'
  );
  expect(darkGray).toBe(white);
  expect(darkGrayLabel).not.toBe(white);
  expect(contrast(darkGray!, darkGrayFill!)).toBeGreaterThanOrEqual(3);

  const [lightGray, lightGrayLabel] = await iconColor('light', 'gray');
  expect(lightGray).toBe(lightGrayLabel);

  const [darkTinted, darkTintedLabel] = await iconColor('dark', 'emerald');
  expect(darkTinted).toBe(darkTintedLabel);
  expect(darkTinted).not.toBe(white);

  const [own] = await iconColor('dark', 'gray', 'color: rgb(255, 0, 0)');
  expect(own).toBe('rgb(255, 0, 0)');
});
