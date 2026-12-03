import {
  afterEach,
  beforeAll,
  beforeEach,
  describe,
  expect,
  it,
} from 'vite-plus/test';
import {contrast, loadTokens} from '../../../test/contrast';
import {renderedShape} from '../../../test/shape';
import {colors} from '@src/constants/colors';
import {variants} from '@src/constants/variants';
import {statusFills} from '@src/constants/statuses';
import './indicator.js';
import '../status/status.js';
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
      for (const fill of fills) {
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
  it.each(statusFills)('paints %s as craft-status does', async (status) => {
    const {dot} = await render(
      theme,
      '--c-surface-default',
      `fill="${status}"`
    );
    const craftStatus = document.createElement('craft-status');
    craftStatus.status = status;
    document.querySelector('[data-theme]')!.append(craftStatus);
    await craftStatus.updateComplete;

    const expected = getComputedStyle(
      craftStatus.shadowRoot!.querySelector('.status')!
    );
    const actual = getComputedStyle(dot);

    expect(actual.backgroundColor).toBe(expected.backgroundColor);
    expect(actual.borderTopColor).toBe(expected.borderTopColor);
  });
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
