import {beforeEach, expect, it} from 'vite-plus/test';
import '../../styles/cp.css';
import './callout.js';
import '../field/field.js';
import type CraftCallout from './callout.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

function isChip(code: Element): boolean {
  const style = getComputedStyle(code);
  return (
    style.display === 'inline-flex' &&
    style.backgroundColor !== 'rgba(0, 0, 0, 0)'
  );
}

it('draws code slotted straight into a callout as a chip', async () => {
  document.body.innerHTML = `
    <craft-callout variant="info">Run <code>php craft up</code></craft-callout>
  `;
  await document.querySelector<CraftCallout>('craft-callout')!.updateComplete;

  expect(isChip(document.querySelector('code')!)).toBe(true);
});

it.each(['tip', 'warning'])(
  'draws code in a field %s as a chip',
  async (slot) => {
    document.body.innerHTML = `
      <craft-field label="Handle">
        <input slot="input" />
        <span slot="${slot}">Use <code>camelCase</code>.</span>
      </craft-field>
    `;
    const field = document.querySelector<
      HTMLElement & {updateComplete: Promise<unknown>}
    >('craft-field')!;
    await field.updateComplete;

    expect(isChip(document.querySelector('code')!)).toBe(true);
  }
);

it('leaves code in a code block and outside callouts alone', async () => {
  document.body.innerHTML = `
    <p><code id="plain">x</code></p>
    <craft-callout variant="info"><pre><code id="block">x</code></pre></craft-callout>
  `;
  await document.querySelector<CraftCallout>('craft-callout')!.updateComplete;

  expect(isChip(document.getElementById('plain')!)).toBe(false);
  expect(isChip(document.getElementById('block')!)).toBe(false);
});
