import {beforeEach, expect, it} from 'vite-plus/test';
import type CraftCombobox from './combobox.js';
import './combobox.js';
import '../../styles/cp.css';

beforeEach(() => {
  document.body.innerHTML = '';
});

async function mount(clearable: boolean): Promise<CraftCombobox> {
  const control = document.createElement('craft-combobox') as CraftCombobox;
  control.style.inlineSize = '20rem';
  control.label = 'Source';
  control.clearable = clearable;
  control.options = [{label: 'A long option label', value: 'a'}];
  control.value = 'a';
  control.innerHTML =
    '<span slot="suffix" style="display: inline-block; inline-size: 80px">Badge</span>';
  document.body.append(control);
  await control.updateComplete;

  return control;
}

it.each([
  ['with', true],
  ['without', false],
])(
  'keeps the text clear of the suffix, which sits before the clear button, %s one',
  async (_, clearable) => {
    const control = await mount(clearable);
    const input = control.querySelector('input')!;
    const suffix = control
      .querySelector('[slot="suffix"]')!
      .getBoundingClientRect();
    const inputBox = input.getBoundingClientRect();
    const textEnd =
      inputBox.right - parseFloat(getComputedStyle(input).paddingInlineEnd);

    expect(textEnd).toBeLessThanOrEqual(suffix.left);

    const clear = control.shadowRoot!.querySelector('.clear');

    if (clearable) {
      expect(suffix.right).toBeLessThanOrEqual(
        clear!.getBoundingClientRect().left
      );
    } else {
      expect(clear).toBeNull();
    }
  }
);
