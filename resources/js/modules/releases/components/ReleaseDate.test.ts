import {afterEach, expect, it} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {languageOf} from '@/test/language-of';
import ReleaseDate from './ReleaseDate.vue';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
  delete window.Craft;
});

it('marks the date with the formatting locale’s language, and leaves the time zone out', () => {
  window.Craft = {
    ...window.Craft,
    language: 'en',
    formattingLocale: 'ro-MD',
    timezone: 'UTC',
  } as typeof window.Craft;
  document.body.append(host);
  app = createApp({
    render: () => h(ReleaseDate, {value: '2026-11-15T14:00:00Z'}),
  });
  app.mount(host);

  expect(host.textContent).toBe('15 nov. 2026, 14:00 UTC');
  expect(languageOf(host, '15 nov. 2026, 14:00')).toBe('ro-MD');
});
