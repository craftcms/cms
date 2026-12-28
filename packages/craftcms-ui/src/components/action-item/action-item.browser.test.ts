import {expect, it} from 'vite-plus/test';
import {contrast} from '../../../test/contrast';
import {Color} from '../../constants/colors';
import {AsyncStates} from '@src/types';
import type CraftActionItem from './action-item.js';
import './action-item.js';

const colors = Object.values(Color);

it.each(['light', 'dark'])(
  'sets a colored icon in the color’s mark color, or black and white in the text color, at 3:1 against the surface in the %s theme',
  async (theme) => {
    await import('../../styles/cp.css');
    document.body.innerHTML = `
      <div data-theme="${theme}" style="background-color: var(--c-surface-raised)">
        ${colors
          .map(
            (color) =>
              `<craft-action-item icon="star" icon-color="${color}">${color}</craft-action-item>`
          )
          .join('')}
      </div>`;
    const surface = getComputedStyle(
      document.querySelector('[data-theme]')!
    ).backgroundColor;
    const failures: string[] = [];

    for (const item of document.querySelectorAll<CraftActionItem>(
      'craft-action-item'
    )) {
      await item.updateComplete;
      const color = item.getAttribute('icon-color')!;
      const icon = item.shadowRoot!.querySelector('craft-icon')!;
      const reference = document.createElement('span');
      reference.style.color = ['black', 'white'].includes(color)
        ? 'var(--c-text-default)'
        : `var(--c-color-${color}-border-normal)`;
      document.querySelector('[data-theme]')!.append(reference);

      expect(getComputedStyle(icon).color, color).toBe(
        getComputedStyle(reference).color
      );
      const ratio = contrast(getComputedStyle(icon).color, surface);
      if (ratio < 3) {
        failures.push(`${color}: ${ratio.toFixed(2)}`);
      }
    }

    expect(failures).toEqual([]);
  }
);

it('sets the icon in the color a custom property holds, when given one', async () => {
  await import('../../styles/cp.css');
  document.body.innerHTML = `
    <div style="--c-test-icon-color: rgb(1, 2, 3)">
      <craft-action-item icon="star" icon-color="--c-test-icon-color">Compare</craft-action-item>
    </div>`;
  const item = document.querySelector<CraftActionItem>('craft-action-item')!;
  await item.updateComplete;

  expect(
    getComputedStyle(item.shadowRoot!.querySelector('craft-icon')!).color
  ).toBe('rgb(1, 2, 3)');
});

// The spinner replaces the icon while an action runs, and the item can still
// be clicked there. A key press afterwards makes whatever has focus match
// :focus-visible.
it('keeps focus on its own button when its spinner is clicked', async () => {
  const {userEvent} = await import('vite-plus/test/browser');
  document.body.innerHTML =
    '<craft-action-item icon="star">Save</craft-action-item>';
  const item = document.querySelector('craft-action-item')!;
  await item.updateComplete;
  item.setState(AsyncStates.Loading);
  await item.updateComplete;
  const spinner = item.shadowRoot!.querySelector('craft-spinner')!;
  await spinner.updateComplete;

  const control =
    item.shadowRoot!.querySelector<HTMLElement>('[part="control"]')!;
  const box = control.getBoundingClientRect();
  const circle = spinner.getBoundingClientRect();
  await userEvent.click(control, {
    position: {
      x: circle.left + circle.width / 2 - box.left,
      y: circle.top + circle.height / 2 - box.top,
    },
  });
  await userEvent.keyboard('{Escape}');

  expect(item.shadowRoot!.activeElement).toBe(control);
  expect(control.matches(':focus-visible')).toBe(true);
});

it.each([
  ['a submenu’s chevron', 'submenu', '.action-item__submenu-icon'],
  ['a shortcut', `shortcut='{"key":"S"}'`, 'craft-shortcut'],
])('centers %s on the label', async (_, attribute, selector) => {
  await import('../../styles/cp.css');
  document.body.innerHTML = `<craft-action-item ${attribute}>Media</craft-action-item>`;
  const item = document.querySelector<CraftActionItem>('craft-action-item')!;
  await item.updateComplete;
  const middle = (element: Element) => {
    const rect = element.getBoundingClientRect();
    return (rect.top + rect.bottom) / 2;
  };
  const suffix = item.shadowRoot!.querySelector(selector)!;

  expect(suffix.getBoundingClientRect().height).toBeGreaterThan(0);
  expect(
    Math.abs(
      middle(suffix) -
        middle(item.shadowRoot!.querySelector('.action-item__label')!)
    )
  ).toBeLessThan(1);
});
