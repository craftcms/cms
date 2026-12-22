import {afterEach, expect, it, vi} from 'vite-plus/test';
import {loadComponents, loadComponentsOnDemand} from './loader';

let observer: MutationObserver | undefined;

afterEach(() => {
  observer?.disconnect();
  document.body.replaceChildren();
  vi.restoreAllMocks();
});

const defined = (tag: string) => customElements.get(tag) !== undefined;

it('loads the components on the page, and others as they are added', async () => {
  document.body.innerHTML = '<craft-status></craft-status>';
  observer = loadComponentsOnDemand();

  await expect
    .poll(() => defined('craft-status'), {timeout: 10_000})
    .toBe(true);
  expect(defined('craft-avatar')).toBe(false);

  document.body.insertAdjacentHTML(
    'beforeend',
    '<section><craft-avatar></craft-avatar></section>'
  );

  await expect
    .poll(() => defined('craft-avatar'), {timeout: 10_000})
    .toBe(true);
  expect(defined('craft-progress')).toBe(false);
});

it('loads only the components it is given', async () => {
  document.body.innerHTML =
    '<craft-empty></craft-empty><craft-spinner></craft-spinner>';

  await loadComponents(['craft-empty']);

  expect(defined('craft-empty')).toBe(true);
  expect(defined('craft-spinner')).toBe(false);
});

it('warns about components site pages can’t use', async () => {
  const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});

  await loadComponents(['craft-permission-tree', 'craft-nope', 'toString']);

  expect(warn.mock.calls.map(([message]) => message)).toEqual([
    '<craft-permission-tree> isn’t available on site pages: it edits control panel permissions.',
    'Craft has no web component called <craft-nope>.',
    'Craft has no web component called <toString>.',
  ]);
  expect(defined('craft-permission-tree')).toBe(false);
});
