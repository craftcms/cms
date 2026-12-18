import {afterEach, expect, it} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {languageOf} from '@/test/language-of';
import CraftDate from './Date.vue';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
  delete window.Craft;
});

function mount(
  value: string | Date,
  language: string,
  formattingLocale: string
) {
  window.Craft = {
    ...window.Craft,
    language,
    formattingLocale,
  } as typeof window.Craft;
  document.body.append(host);
  app = createApp({render: () => h(CraftDate, {value})});
  app.mount(host);
}

it('reads a date written in another language in that language', () => {
  mount(new Date(2026, 10, 9), 'en', 'ro-MD');

  expect(languageOf(host, '9 noiembrie 2026')).toBe('ro-MD');
});

it('leaves a date in the interface language unmarked', () => {
  mount('2026-11-09T12:00:00', 'en', 'en-GB');

  expect(languageOf(host, '9 November 2026')).toBeNull();
});
