import {beforeEach, expect, it} from 'vite-plus/test';
import type CraftSwitch from './switch.js';
import './switch.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

it('fires input and change that reach listeners outside the shadow root it is in', async () => {
  const host = document.createElement('div');
  document.body.append(host);
  host.attachShadow({mode: 'open'}).innerHTML =
    '<craft-switch label="Enabled"></craft-switch>';
  const element = host.shadowRoot!.querySelector('craft-switch')!;
  await element.updateComplete;
  const seen: string[] = [];
  for (const type of ['input', 'change']) {
    document.body.addEventListener(type, (event) =>
      seen.push(`${type}:${(event.target as Element).localName}`)
    );
  }

  element.querySelector('craft-switch-button')!.click();
  element.turnOff();

  expect(seen).toEqual(['input:div', 'change:div', 'change:div']);
});

it('is only as tall as its switch', async () => {
  await import('../../styles/shared/color-palette.css');
  await import('../../styles/shared/colorable.css');
  await import('../../styles/shared/variables.css');
  await import('../../styles/shared/tokens.css');

  for (const size of ['small', 'medium']) {
    document.body.innerHTML = `<craft-switch label="Enabled" size="${size}"></craft-switch>`;
    const element = document.querySelector('craft-switch') as CraftSwitch;
    await element.updateComplete;

    const group = element.shadowRoot!.querySelector('.form-field__group-two')!;
    const button = element.querySelector('craft-switch-button')!;

    const height = button.getBoundingClientRect().height;

    expect(height, size).toBeGreaterThan(0);
    expect(group.getBoundingClientRect().height, size).toBe(height);
  }
});

it('centers its switch on the first line of a wrapping state label, at both sizes', async () => {
  await import('../../styles/shared/color-palette.css');
  await import('../../styles/shared/colorable.css');
  await import('../../styles/shared/variables.css');
  await import('../../styles/shared/tokens.css');

  for (const size of ['small', 'medium']) {
    document.body.innerHTML = `<div style="width: 320px; font: 16px/1.5 sans-serif"><craft-switch label="Visibility" size="${size}" off-label="Hidden from everyone except the people who can edit this entry"></craft-switch></div>`;
    const container = document.body.firstElementChild!;
    const element = document.querySelector('craft-switch') as CraftSwitch;
    await element.updateComplete;

    const button = element
      .querySelector('craft-switch-button')!
      .getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(
      element.shadowRoot!.querySelector('.state-label')!
    );
    const lines = Array.from(range.getClientRects());
    const firstLine = lines[0]!;

    expect(lines.length, size).toBeGreaterThan(1);
    expect(
      Math.abs(
        firstLine.top + firstLine.height / 2 - (button.top + button.height / 2)
      ),
      size
    ).toBeLessThanOrEqual(1);
    for (const line of lines) {
      expect(line.left, size).toBe(firstLine.left);
      expect(line.right, size).toBeLessThanOrEqual(
        container.getBoundingClientRect().right
      );
    }
  }
});
