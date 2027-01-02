import {afterEach, expect, it} from 'vite-plus/test';
import './icon.js';

afterEach(() => {
  document.body.innerHTML = '';
  document.documentElement.removeAttribute('dir');
});

function scales(dir: 'ltr' | 'rtl', names: string[]): string[] {
  document.documentElement.dir = dir;
  document.body.innerHTML = names
    .map((name) => `<craft-icon name="${name}"></craft-icon>`)
    .join('');

  return [...document.querySelectorAll('craft-icon')].map(
    (icon) => getComputedStyle(icon).scale
  );
}

const mirrored = [
  'wrench',
  'tool',
  'arrow-up-right-from-square',
  'external',
  'check',
  'circle-check',
  'done',
  'square-check',
  'check-double',
  'magnifying-glass',
  'search',
];

it('mirrors icons that point a way in right-to-left layouts', () => {
  expect(scales('rtl', mirrored)).toEqual(mirrored.map(() => '-1 1'));
});

it('leaves them as they are in left-to-right layouts', () => {
  expect(scales('ltr', mirrored)).toEqual(mirrored.map(() => 'none'));
});

it('leaves arrows and chevrons alone, since they’re named for the way they point', () => {
  expect(scales('rtl', ['arrow-right', 'chevron-left', 'gear'])).toEqual([
    'none',
    'none',
    'none',
  ]);
});

it('gives slotted SVGs without a fill the text color, and keeps fills they set', async () => {
  document.body.innerHTML = `
    <div style="color: rgb(0, 128, 0)">
      <craft-icon id="plain"><svg viewBox="0 0 16 16"><circle r="7"/></svg></craft-icon>
      <craft-icon id="own-root"><svg fill="rgb(255, 0, 0)" viewBox="0 0 16 16"><circle r="7"/></svg></craft-icon>
      <craft-icon id="own-child"><svg viewBox="0 0 16 16"><circle fill="rgb(0, 0, 255)" r="7"/></svg></craft-icon>
    </div>`;
  await Promise.all(
    [...document.querySelectorAll('craft-icon')].map(
      (icon) =>
        (icon as HTMLElement & {updateComplete: Promise<unknown>})
          .updateComplete
    )
  );

  const fill = (id: string) =>
    getComputedStyle(document.querySelector(`#${id} circle`)!).fill;
  expect(fill('plain')).toBe('rgb(0, 128, 0)');
  expect(fill('own-root')).toBe('rgb(255, 0, 0)');
  expect(fill('own-child')).toBe('rgb(0, 0, 255)');
});
