import {actionClient} from '@craftcms/ui';
import {createApp, h, type App} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {languageOf} from '@/test/language-of';
import ActivityTimeline from './ActivityTimeline.vue';

let app: App;
const host = document.createElement('div');

afterEach(() => {
  app.unmount();
  host.remove();
  vi.restoreAllMocks();
});

it('reads each day’s heading in the language it’s written in', async () => {
  const event = (
    id: string,
    date: string,
    label: string,
    lang: string | null
  ) => ({
    id,
    component: 'div',
    props: {},
    formattedOccurredAt: {date, dateLabel: label, dateLang: lang},
  });
  vi.spyOn(actionClient, 'request').mockResolvedValue({
    data: {
      events: [
        event('1', '2026-11-04', '4 nov. 2026', 'ro-MD'),
        event('2', '2026-11-05', '05.11.2026', null),
      ],
    },
  } as never);
  document.body.append(host);
  app = createApp({
    render: () =>
      h(ActivityTimeline, {
        active: true,
        url: '/activity',
        elementType: 'Entry',
        elementId: 1,
        siteId: 1,
      }),
  });
  app.mount(host);
  await vi.waitFor(() => expect(host.querySelectorAll('h4')).toHaveLength(2));

  expect(languageOf(host, '4 nov. 2026')).toBe('ro-MD');
  expect(languageOf(host, '05.11.2026')).toBeNull();
});
