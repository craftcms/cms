import {expect, it} from 'vite-plus/test';
import '../styles/cp.css';
import './checkbox/checkbox.js';
import './radio/radio.js';

it.each([
  ['', 16],
  ['--c-choice-size: 20px', 20],
  ['--c-checkbox-size: 20px', 20],
  ['--c-size-control-md: 48px', 16],
])('sizes checkboxes and radios with "%s"', async (css, size) => {
  document.body.innerHTML = `
    <div data-theme="light">
      <div style="${css}">
        <craft-checkbox label="Checkbox"></craft-checkbox>
        <craft-radio label="Radio"></craft-radio>
      </div>
    </div>`;

  for (const name of ['craft-checkbox', 'craft-radio'] as const) {
    const choice = document.querySelector(name)!;
    await choice.updateComplete;
    const {width, height} = choice
      .querySelector('input')!
      .getBoundingClientRect();

    expect([width, height], name).toEqual([size, size]);
  }
});
