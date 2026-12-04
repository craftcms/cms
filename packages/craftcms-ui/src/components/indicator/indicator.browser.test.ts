import {
  afterEach,
  beforeAll,
  beforeEach,
  describe,
  expect,
  it,
} from 'vite-plus/test';
import {cdp} from 'vite-plus/test/browser';
import {contrast, loadTokens} from '../../../test/contrast';
import {outlineContrast, renderedShape} from '../../../test/shape';
import {colors} from '@src/constants/colors';
import {neutralColors, paletteColors} from '@src/constants/colors.data';
import {variants} from '@src/constants/variants';
import {statusFills} from '@src/constants/statuses';
import './indicator.js';
import '../status/status.js';
import '../card/card.js';
import type CraftIndicator from './indicator.js';

const themes = ['light', 'dark'];

const surfaces = [
  '--c-surface-default',
  '--c-surface-sunken',
  '--c-color-accent-fill-quiet',
];

const fills = [
  ...colors.filter((color) => color !== 'white' && color !== 'black'),
  ...variants,
  'accent',
];

beforeAll(loadTokens);

beforeEach(() => {
  document.body.innerHTML = '';
});

async function render(
  theme: string,
  surface: string,
  attributes: string
): Promise<{dot: HTMLElement; background: string}> {
  document.body.innerHTML = `
    <div data-theme="${theme}" style="background-color: var(${surface})">
      <craft-indicator ${attributes}></craft-indicator>
    </div>`;
  const indicator = document.querySelector<CraftIndicator>('craft-indicator')!;
  await indicator.updateComplete;

  return {
    dot: indicator.shadowRoot!.querySelector<HTMLElement>('.indicator')!,
    background: getComputedStyle(indicator.parentElement!).backgroundColor,
  };
}

describe.each(themes)('in the %s theme', (theme) => {
  it.each(surfaces)(
    'draws every solid fill at 3:1 against %s',
    async (surface) => {
      // A warning dot leans on its ring instead (see below).
      for (const fill of fills.filter((fill) => fill !== 'warning')) {
        const {dot, background} = await render(
          theme,
          surface,
          `fill="${fill}"`
        );

        expect(
          contrast(getComputedStyle(dot).backgroundColor, background),
          fill
        ).toBeGreaterThanOrEqual(3);
      }
    }
  );

  it.each(surfaces)(
    'draws every hollow ring at 3:1 against %s',
    async (surface) => {
      for (const fill of fills) {
        const {dot, background} = await render(
          theme,
          surface,
          `fill="${fill}" appearance="outline"`
        );
        const style = getComputedStyle(dot);

        expect(style.backgroundColor, fill).toBe('rgba(0, 0, 0, 0)');
        expect(
          contrast(style.borderTopColor, background),
          fill
        ).toBeGreaterThanOrEqual(3);
      }
    }
  );

  it.each(theme === 'dark' ? ['black'] : ['white', 'black'])(
    'rings a %s dot at 3:1 against its own fill',
    async (fill) => {
      const {dot} = await render(
        theme,
        '--c-surface-default',
        `fill="${fill}"`
      );
      const style = getComputedStyle(dot);

      expect(
        contrast(style.borderTopColor, style.backgroundColor)
      ).toBeGreaterThanOrEqual(3);
    }
  );
});

describe.each(themes)('a status fill in the %s theme', (theme) => {
  it.each([
    ...statusFills.map((status) => [status, status] as const),
    ['success', 'enabled'] as const,
  ])('paints %s as craft-status paints %s', async (fill, status) => {
    const {dot} = await render(theme, '--c-surface-default', `fill="${fill}"`);
    const craftStatus = document.createElement('craft-status');
    craftStatus.status = status;
    document.querySelector('[data-theme]')!.append(craftStatus);
    await craftStatus.updateComplete;

    const expected = getComputedStyle(
      craftStatus.shadowRoot!.querySelector('.indicator')!
    );
    const actual = getComputedStyle(dot);

    expect(actual.backgroundColor).toBe(expected.backgroundColor);
    expect(actual.borderTopColor).toBe(expected.borderTopColor);
  });
});

/**
 * With the use-shapes preference on, the triangle's clip cuts its box border
 * off both sloped sides, so the ring a selected card's header sets has to
 * reach every edge some other way.
 */
describe.each(themes)('a pending triangle in the %s theme', (theme) => {
  afterEach(() => {
    document.body.classList.remove('use-shapes');
  });

  it('is outlined at 3:1 along every edge in a selected card header', async () => {
    document.body.classList.add('use-shapes');
    const cardColors = [
      null,
      ...paletteColors.filter(
        (color) => !(neutralColors as readonly string[]).includes(color)
      ),
    ];
    document.body.innerHTML = `<div data-theme="${theme}">${cardColors
      .map(
        (color) =>
          `<craft-card active ${color ? `data-color="${color}"` : ''} data-case="${color ?? 'uncolored'}"><span slot="label">Block</span><span slot="actions"><span style="display: inline-flex; zoom: 4"><craft-indicator fill="pending" shape="triangle" style="font-size: 25px"></craft-indicator></span></span></craft-card>`
      )
      .join('')}</div>`;
    const elements = [
      ...document.querySelectorAll('craft-card, craft-indicator'),
    ] as (Element & {updateComplete: Promise<unknown>})[];
    await Promise.all(elements.map((element) => element.updateComplete));

    const failures: string[] = [];

    for (const card of document.querySelectorAll<HTMLElement>('craft-card')) {
      const indicator = card.querySelector<CraftIndicator>('craft-indicator')!;
      const wrapper = indicator.parentElement!;
      wrapper.scrollIntoView({block: 'center'});
      expect(
        renderedShape(
          indicator.shadowRoot!.querySelector<HTMLElement>('.indicator')!
        ),
        card.dataset.case
      ).toBe('triangle');

      for (const [edge, ratio] of Object.entries(
        await outlineContrast(wrapper)
      )) {
        if (ratio < 3) {
          failures.push(
            `${card.dataset.case} ${edge} edge: ${ratio.toFixed(2)}`
          );
        }
      }
    }

    expect(failures).toEqual([]);
  });
});

describe.each(themes)('a warning dot in the %s theme', (theme) => {
  it.each(surfaces)(
    'takes the warning solid, ringed at 3:1 against %s',
    async (surface) => {
      const {dot, background} = await render(theme, surface, 'fill="warning"');
      const style = getComputedStyle(dot);
      document.body.insertAdjacentHTML(
        'beforeend',
        `<div data-theme="${theme}" style="color: var(--c-color-warning-fill-loud)"></div>`
      );
      const solid = getComputedStyle(document.body.lastElementChild!).color;

      expect(style.backgroundColor).toBe(solid);
      expect(
        Math.max(
          contrast(style.backgroundColor, background),
          contrast(style.borderTopColor, background)
        )
      ).toBeGreaterThanOrEqual(3);
    }
  );
});

it('draws a white dot solid, like a gray one, in the dark theme', async () => {
  const {dot, background} = await render(
    'dark',
    '--c-surface-default',
    'fill="white"'
  );
  const style = getComputedStyle(dot);

  expect(style.borderTopColor).toBe(style.backgroundColor);
  expect(contrast(style.backgroundColor, background)).toBeGreaterThanOrEqual(3);
});

describe('shapes', () => {
  async function renderShape(shape: string): Promise<HTMLElement> {
    document.body.insertAdjacentHTML(
      'beforeend',
      `<craft-indicator shape="${shape}" fill="sky" style="font-size: 100px"></craft-indicator>`
    );
    const indicator = document.body.lastElementChild as CraftIndicator;
    await indicator.updateComplete;

    return indicator.shadowRoot!.querySelector<HTMLElement>('.indicator')!;
  }

  afterEach(() => {
    document.body.classList.remove('use-shapes');
  });

  it.each(['circle', 'square', 'triangle', 'diamond'])(
    'draws a %s with the use-shapes preference on',
    async (shape) => {
      document.body.classList.add('use-shapes');

      expect(renderedShape(await renderShape(shape))).toBe(shape);
    }
  );

  it.each(['square', 'triangle', 'diamond'])(
    'draws a %s dot as a circle with the use-shapes preference off',
    async (shape) => {
      expect(renderedShape(await renderShape(shape))).toBe('circle');
    }
  );
});

describe('in forced colors mode', () => {
  afterEach(async () => {
    await cdp().send('Emulation.setEmulatedMedia', {features: []});
  });

  it.each(['red', 'warning', 'enabled', '#ff0000'])(
    'keeps a solid %s dot outlined along every edge',
    async (fill) => {
      await cdp().send('Emulation.setEmulatedMedia', {
        features: [{name: 'forced-colors', value: 'active'}],
      });
      document.body.innerHTML = `<div style="display: inline-block; padding: 8px; line-height: 0"><craft-indicator fill="${fill}" style="font-size: 25px; zoom: 4"></craft-indicator></div>`;
      const indicator =
        document.querySelector<CraftIndicator>('craft-indicator')!;
      await indicator.updateComplete;

      const edges = await outlineContrast(indicator.parentElement!);

      for (const [edge, ratio] of Object.entries(edges)) {
        expect(ratio, `${edge} edge`).toBeGreaterThanOrEqual(3);
      }
    }
  );
});
