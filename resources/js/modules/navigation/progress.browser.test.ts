import {afterEach, beforeAll, beforeEach, expect, it, vi} from 'vite-plus/test';
import {installNavigationProgress} from './progress';

beforeAll(() => {
  installNavigationProgress();
});

beforeEach(() => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
});

afterEach(() => {
  vi.useRealTimers();
  document.getAnimations().forEach((animation) => animation.cancel());
});

/** How far the bar is filled, as it's drawn. */
function filled(): number {
  const fill = document.querySelector('.cp-navigation-progress__fill')!;

  return new DOMMatrix(getComputedStyle(fill).transform).a;
}

/** Fires an Inertia router event, as the router does on the document. */
function fire(type: 'start' | 'finish', visit: object): void {
  document.dispatchEvent(new CustomEvent(`inertia:${type}`, {detail: {visit}}));
}

async function showDelayedVisit(): Promise<void> {
  await vi.runOnlyPendingTimersAsync();
  const fill = document.querySelector('.cp-navigation-progress__fill')!;
  const [animation] = fill.getAnimations();
  expect(animation).toBeDefined();
  animation!.pause();
  animation!.currentTime = 4000;
  expect(filled()).toBeGreaterThan(0);
}

async function finishVisit(): Promise<void> {
  const bar = document.querySelector('.cp-navigation-progress')!;
  const [fadeOut] = bar.getAnimations();
  expect(fadeOut).toBeDefined();
  fadeOut!.finish();
  await fadeOut!.finished;
  expect(filled()).toBe(0);
}

it('shows a visit that runs past the delay, and empties once it finishes', async () => {
  const visit = {showProgress: true};

  fire('start', visit);
  expect(filled()).toBe(0);

  await showDelayedVisit();

  fire('finish', Object.assign(visit, {completed: true}));

  await finishVisit();
});

it('leaves silent visits alone, and carries on through an interrupted one', async () => {
  fire('start', {showProgress: false});
  await vi.runOnlyPendingTimersAsync();
  expect(
    document.querySelector('.cp-navigation-progress__fill')!.getAnimations()
  ).toHaveLength(0);
  expect(filled()).toBe(0);

  // The replaced visit finishes after its replacement has started.
  const replaced = {showProgress: true};
  const replacement = {showProgress: true};
  fire('start', replaced);
  fire('start', replacement);
  fire('finish', Object.assign(replaced, {interrupted: true}));

  await showDelayedVisit();

  fire('finish', Object.assign(replacement, {completed: true}));
  await finishVisit();
});
