import {afterEach, expect, it} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {languageOf} from '@/test/language-of';
import Release from './Release.vue';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
  delete window.Craft;
});

it('reads a release date written in another language in that language', () => {
  window.Craft = {
    ...window.Craft,
    language: 'en',
    formattingLocale: 'ro-MD',
  } as typeof window.Craft;
  document.body.append(host);
  app = createApp({
    render: () => h(Release, {version: '6.1.0', date: '2026-11-09T12:00:00'}),
  });
  app.mount(host);

  expect(languageOf(host, '9 nov. 2026')).toBe('ro-MD');
});
