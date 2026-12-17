import {expect, it} from 'vite-plus/test';
import '../../styles/cp.css';
import './icon-text.js';

const LONG = 'A label long enough to wrap onto several lines in a narrow box';

async function mount(markup: string, font = '16px/1.5') {
  document.body.innerHTML = `<div style="font: ${font} sans-serif; inline-size: 160px">${markup}</div>`;
  const element = document.querySelector('craft-icon-text')!;
  await element.updateComplete;

  const range = document.createRange();
  range.selectNodeContents(element.querySelector('[data-text]')!);
  const lines = [...range.getClientRects()];
  const icon = element.querySelector('[slot="icon"]')!.getBoundingClientRect();
  const middle = (rect: DOMRect) => rect.top + rect.height / 2;

  return {
    lines: new Set(lines.map(({top}) => top)).size,
    offset: Math.abs(middle(icon) - middle(lines[0]!)),
    icon,
    text: lines[0]!,
  };
}

const icon = (size: number) =>
  `<span slot="icon" style="inline-size: ${size}px; block-size: ${size}px"></span>`;

it.each([8, 16, 24, 40])(
  'centers a %ipx icon on the first line of wrapped text',
  async (size) => {
    const {lines, offset} = await mount(
      `<craft-icon-text>${icon(size)}<span data-text>${LONG}</span></craft-icon-text>`
    );

    expect(lines).toBeGreaterThan(2);
    expect(offset).toBeLessThanOrEqual(1);
  }
);

it.each(['12px/1', '16px/2', '28px/1.2'])(
  'stays centered in a font of %s',
  async (font) => {
    const {lines, offset} = await mount(
      `<craft-icon-text>${icon(16)}<span data-text>${LONG}</span></craft-icon-text>`,
      font
    );

    expect(lines).toBeGreaterThan(2);
    expect(offset).toBeLessThanOrEqual(1);
  }
);

it.each(['14px/1.2', '20px/1.2', '20px/1.8'])(
  'stays centered around a wrapped heading with a font of %s and a margin',
  async (font) => {
    const {lines, offset} = await mount(
      `<craft-icon-text>${icon(16)}<h3 data-text style="font: ${font} sans-serif; margin: 12px 0">${LONG}</h3></craft-icon-text>`
    );

    expect(lines).toBeGreaterThan(2);
    expect(offset).toBeLessThanOrEqual(2);
  }
);

it('keeps the icon’s size and the text inside the box', async () => {
  const result = await mount(
    `<craft-icon-text>${icon(16)}<span data-text>${'unbroken'.repeat(10)}</span></craft-icon-text>`
  );
  const box = document
    .querySelector('craft-icon-text')!
    .getBoundingClientRect();

  expect(result.icon.width).toBe(16);
  expect(result.text.left).toBeGreaterThan(result.icon.right);
  expect(result.text.right).toBeLessThanOrEqual(box.right);
});
