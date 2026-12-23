import {afterEach, expect, it} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {languageOf} from '@/test/language-of';
import {phrasePart} from '@/common/utils/phrase';
import TranslatedPhrase from './TranslatedPhrase.vue';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
});

it('puts each part in its place in the phrase, keeping its own language', () => {
  document.body.append(host);
  app = createApp({
    render: () =>
      h(
        TranslatedPhrase,
        {text: `Publicat ${phrasePart('date')}, de ${phrasePart('author')}`},
        {
          date: () => h('span', {lang: 'en-US'}, 'Nov 15, 2026'),
          author: () => 'Ada',
        }
      ),
  });
  app.mount(host);

  expect(host.textContent).toBe('Publicat Nov 15, 2026, de Ada');
  expect(languageOf(host, 'Nov 15, 2026')).toBe('en-US');
});
