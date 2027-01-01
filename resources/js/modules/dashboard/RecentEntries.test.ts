import {afterEach, expect, it} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {languageOf} from '@/test/language-of';
import RecentEntries from './RecentEntries.vue';
import type {DashboardWidget} from './types';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
});

it('reads each entry’s date in the language it’s written in', () => {
  const entry = (id: number, dateLabel: string, dateLang: string | null) => ({
    id,
    url: null,
    title: `Entry ${id}`,
    dateLabel,
    dateLang,
  });
  document.body.append(host);
  app = createApp({
    render: () =>
      h(RecentEntries, {
        widget: {
          data: {
            entries: [
              entry(1, 'Monday', null),
              entry(2, '4 nov. 2026', 'ro-MD'),
            ],
          },
        } as unknown as DashboardWidget,
      }),
  });
  app.mount(host);

  expect(languageOf(host, 'Monday')).toBeNull();
  expect(languageOf(host, '4 nov. 2026')).toBe('ro-MD');
});
