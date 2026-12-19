import {afterEach, expect, it} from 'vite-plus/test';
import {cdp, userEvent} from 'vite-plus/test/browser';
import type CraftSpinner from './spinner.js';
import './spinner.js';

async function createSpinner(): Promise<CraftSpinner> {
  await import('../../styles/cp.css');
  document.body.innerHTML = `<craft-spinner label="Loading entries"></craft-spinner>`;
  const spinner = document.querySelector<CraftSpinner>('craft-spinner')!;
  await spinner.updateComplete;
  return spinner;
}

afterEach(async () => {
  await cdp().send('Emulation.setEmulatedMedia', {features: []});
  document.body.innerHTML = '';
});

it('stops rotating when reduced motion is preferred', async () => {
  const spinner = await createSpinner();
  const arc = spinner.shadowRoot!.querySelector('.spinner')!;
  expect(getComputedStyle(arc, '::before').animationName).toBe('rotator');

  await cdp().send('Emulation.setEmulatedMedia', {
    features: [{name: 'prefers-reduced-motion', value: 'reduce'}],
  });
  expect(matchMedia('(prefers-reduced-motion: reduce)').matches).toBe(true);

  expect(getComputedStyle(arc, '::before').animationName).toBe('none');
});

it('shows the focus ring when it takes focus from the keyboard', async () => {
  const spinner = await createSpinner();
  const probe = document.createElement('div');
  probe.style.outlineColor = 'var(--c-color-focus-outline)';
  document.body.append(probe);
  const ringColor = getComputedStyle(probe).outlineColor;

  await userEvent.keyboard('{Shift}');
  spinner.focus();
  const wrapper = spinner.shadowRoot!.querySelector('.wrapper')!;
  expect(wrapper.matches(':focus-visible')).toBe(true);

  const style = getComputedStyle(wrapper);
  expect(style.outlineStyle).toBe('solid');
  expect(style.outlineColor).toBe(ringColor);
});

it('keeps the gap in its ring in forced colors', async () => {
  const spinner = await createSpinner();
  await cdp().send('Emulation.setEmulatedMedia', {
    features: [{name: 'forced-colors', value: 'active'}],
  });
  expect(matchMedia('(forced-colors: active)').matches).toBe(true);

  const probe = document.createElement('div');
  probe.style.cssText =
    'forced-color-adjust: none; color: CanvasText; background-color: Canvas';
  document.body.append(probe);
  const {color: text, backgroundColor: canvas} = getComputedStyle(probe);

  const arc = getComputedStyle(
    spinner.shadowRoot!.querySelector('.spinner')!,
    '::before'
  );
  expect(arc.borderRightColor).toBe(text);
  expect(arc.borderBottomColor).toBe(text);
  expect(arc.borderTopColor).toBe(canvas);
  expect(arc.borderLeftColor).toBe(canvas);
});
